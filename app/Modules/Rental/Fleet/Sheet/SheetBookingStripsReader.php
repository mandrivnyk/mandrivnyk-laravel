<?php

namespace App\Modules\Rental\Fleet\Sheet;

use DateTimeImmutable;
use DateTimeInterface;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use SimpleXMLElement;
use XMLReader;
use ZipArchive;

/**
 * P-144: reads the DAY cells of the owner's rental spreadsheet into a list of strips.
 * A strip is one unit held from its first legend code to the code that closes it.
 *
 * P-122 stopped at the month row. This reader goes below it, so the privacy boundary is different
 * and stricter:
 *
 *  - a day cell is classified the moment it is read (legend code / number / text / short token /
 *    Latin look-alike of a legend code) and ONLY the class survives. The value is never stored,
 *    never logged, never put in an exception. Nothing below this line can print a note, because
 *    nothing below this line has one;
 *  - everything that is not a legend code is named by COORDINATE: sheet, block, column, day;
 *  - every cell access goes through {@see self::cell()} and is logged in {@see self::accessLog()};
 *    the tests assert which rows and columns are ever touched;
 *  - cell comments (where the phone numbers also live) are not read at all: openspout does not
 *    open them, and the colour pass below looks at `r` and `s` attributes only.
 *
 * Colour is not a source. The legend is the codes; the colour pass only names coloured day cells
 * that no code explains. Nothing is guessed: what does not fit is listed.
 */
final class SheetBookingStripsReader
{
    /** Legend (docs/migration/04-rental-operations.md) with the ladder of ADR 0010. С closes, it has no rank. */
    public const CODES = ['УБ' => 1, 'ОБ' => 2, 'З' => 3, 'НП' => 3, 'С' => 0];

    private const MARKER = 'общее кол-во';

    private const QUANTITY_MARKER = 'кол-во';

    private const MONTHS = [
        'январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь',
        'січень', 'лютий', 'березень', 'квітень', 'травень', 'червень', 'липень', 'серпень', 'вересень', 'жовтень', 'листопад', 'грудень',
    ];

    private const CALENDARS = [
        'Палатки', 'Рюкзаки', 'Спальники', 'Коврики', 'Остальное', 'Снегоступы лыжи', 'лыжи беговые',
    ];

    /** Calendar sheets whose header names single items, not models (P-125): no strip can be given a model. */
    private const ITEM_SHEETS = ['шлемы'];

    /** Latin letters that look like a Cyrillic legend letter. Reported apart, never counted as a code. */
    private const LOOKALIKE = ['C' => 'С', 'c' => 'с', 'H' => 'Н', 'O' => 'О', 'o' => 'о'];

    /** P-164: see {@see self::dropEdgeMarks()}. */
    private const EDGE_MARK_MIN = 10;

    private const EDGE_MARK_SHARE = 0.8;

    private bool $colourStrips = false;

    /** @var list<array{string,int,int,string}> */
    private array $log = [];

    /** @var array<string,list<array<string,mixed>>> sheet => unread entries (raw, one per cell/column/day) */
    private array $unread = [];

    /** @var list<array<string,mixed>> */
    private array $blocks = [];

    /** @var array<string,array<string,list<array<string,mixed>>>> sheet => unit key => events */
    private array $events = [];

    /** @var list<array<string,mixed>> day areas for the colour pass */
    private array $areas = [];

    /** @var list<string> */
    private array $skipped = [];

    /** @return list<array{string,int,int,string}> [sheet, 1-based row, column index, phase] */
    public function accessLog(): array
    {
        return $this->log;
    }

    /**
     * P-164 (owner's rule, 2026-10-09): a coloured day cell IS occupancy, the code only says which kind.
     * With this on, coloured cells that no code strip covers become strips with EMPTY `codes` ("kind
     * unknown"), instead of being listed as unread. Off by default: the 2023-25 file keeps its 785 strips.
     */
    public function withColourStrips(bool $on = true): self
    {
        $this->colourStrips = $on;

        return $this;
    }

    public function read(string $path): SheetStripsResult
    {
        $this->log = [];
        $this->unread = [];
        $this->blocks = [];
        $this->events = [];
        $this->areas = [];
        $this->skipped = [];

        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("File not found or unreadable: {$path}");
        }
        if (! str_starts_with((string) file_get_contents($path, false, null, 0, 4), "PK\x03\x04")) {
            throw new RuntimeException('Not an xlsx file (no zip signature): '.$path);
        }

        $options = new Options;
        $options->SHOULD_LOAD_MERGE_CELLS = true;
        $reader = new Reader($options);
        try {
            $reader->open($path);
        } catch (\Throwable $e) {
            throw new RuntimeException('Cannot open as xlsx: '.$e->getMessage(), 0, $e);
        }

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $name = $this->clean((string) $sheet->getName());
                if (in_array($name, self::ITEM_SHEETS, true)) {
                    $this->note($name, '', 'item-sheet-not-read', 0, 0, 0);

                    continue;
                }
                if (! in_array($name, self::CALENDARS, true)) {
                    $this->skipped[] = $name;

                    continue;
                }
                $this->readSheet($name, $sheet->getRowIterator(), $this->mergeIndex($sheet->getMergeCells()));
            }
        } finally {
            $reader->close();
        }

        $strips = [];
        foreach ($this->events as $sheet => $units) {
            ksort($units, SORT_STRING);
            foreach ($units as $unitKey => $events) {
                foreach ($this->chain($sheet, $unitKey, $events) as $s) {
                    $strips[] = $s;
                }
            }
        }
        usort($strips, fn ($a, $b) => strcmp($a['sheet'], $b['sheet']) ?: strcmp($a['model'], $b['model'])
            ?: strcmp($a['unit_key'], $b['unit_key']) ?: strcmp($a['from'], $b['from']) ?: strcmp($a['to'], $b['to']));

        $strips = array_merge($strips, $this->colourPass($path, $strips));
        usort($strips, fn ($a, $b) => strcmp($a['sheet'], $b['sheet']) ?: strcmp($a['model'], $b['model'])
            ?: strcmp($a['unit_key'], $b['unit_key']) ?: strcmp($a['from'], $b['from']) ?: strcmp($a['to'], $b['to']));

        sort($this->skipped, SORT_STRING);

        return new SheetStripsResult($strips, $this->compress(), $this->blocks, $this->skipped);
    }

    // ---------------------------------------------------------------- sheet scan

    /**
     * @param  iterable<Row>  $rows
     * @param  array<int,array<int,array{int,int}>>  $merges  row => start col => [end row, end col]
     */
    private function readSheet(string $sheet, iterable $rows, array $merges): void
    {
        $lastYear = '';
        $ring = [];
        $block = null;
        $seen = [];
        $lastIndex = null;

        foreach ($rows as $n => $row) {
            $n = (int) $n;
            // A day row of the open block: the calendar says which rows are days (row = month row + day).
            if ($block !== null && $n > $block['monthRow'] + $block['days']) {
                $this->finish($sheet, $block, $merges, 0);
                $block = null;
            }
            if ($block !== null) {
                $a = $this->cell($sheet, $n, $row, 0, 'day');
                if ($this->isHeaderLike($a)) {
                    $this->finish($sheet, $block, $merges, $n - $block['monthRow']);
                    $block = null;
                } else {
                    $this->dayRow($sheet, $n, $row, $a, $block);

                    continue;
                }
            }

            $rawA = $this->cell($sheet, $n, $row, 0, 'scan');
            $a = $this->norm($rawA);
            if ($rawA !== null && ! $rawA instanceof DateTimeInterface && preg_match('/^\d{4}(\.0)?$/', trim((string) $rawA))) {
                $lastYear = substr(trim((string) $rawA), 0, 4);
            }
            if ($this->isMonth($rawA)) {
                $block = $this->startBlock($sheet, $n, $row, $rawA, $ring, $lastYear, $merges, $seen, $lastIndex);
                if ($block !== null) {
                    $lastIndex = $block['mi'];
                }
            }
            $ring[] = [$n, $row, $a];
            $ring = array_slice($ring, -3);
        }
        if ($block !== null) {
            $this->finish($sheet, $block, $merges, 0);
        }
    }

    /**
     * @param  array<int,array{int,mixed,string}>  $ring
     * @param  array<int,array<int,array{int,int}>>  $merges
     * @param  array<string,int>  $seen
     * @return array<string,mixed>|null
     */
    private function startBlock(string $sheet, int $n, Row $row, mixed $monthCell, array $ring, string $lastYear, array $merges, array &$seen, ?int $lastIndex): ?array
    {
        $fromLabel = $monthCell instanceof DateTimeInterface;
        if ($fromLabel) {
            $year = (int) $monthCell->format('Y');
            $month = (int) $monthCell->format('n');
        } else {
            $label = $this->norm($monthCell);
            $month = 0;
            foreach (self::MONTHS as $i => $m) {
                if (str_starts_with($label, $m)) {
                    $month = ($i % 12) + 1;
                    break;
                }
            }
            $year = preg_match('/\d{4}/', $label, $q) ? (int) $q[0] : ($lastYear !== '' ? (int) $lastYear : 0);
        }
        $where = "row {$n}";
        if ($year === 0 || $month === 0) {
            $this->note($sheet, $where, 'block-year-unknown', 0, 0, 0);

            return null;
        }
        $ym = sprintf('%04d-%02d', $year, $month);
        $seen[$ym] = ($seen[$ym] ?? 0) + 1;
        $label = $seen[$ym] > 1 ? $ym.'#'.$seen[$ym] : $ym;
        $mi = $year * 12 + $month;
        if ($lastIndex !== null && $mi <= $lastIndex) {
            $this->note($sheet, $label, 'block-not-after-previous', 0, 0, 0);
        }
        if ($seen[$ym] > 1) {
            $this->note($sheet, $label, 'duplicate-month-block', 0, 0, 0);
        }

        // header: the model row (this one) and, when there is one, the "Кол-во" row just above it
        $names = $this->cells($sheet, $n, $row, 'header');
        unset($names[0]);
        $qty = [];
        foreach (array_reverse(array_slice($ring, -2)) as [$rn, $rrow, $ra]) {
            if ($ra === self::QUANTITY_MARKER && $rn >= $n - 2) {
                $qty = $this->cells($sheet, $rn, $rrow, 'header');
                unset($qty[0]);
                break;
            }
        }
        $unrecognised = false;
        foreach ($names as $v) {
            if (is_int($v) || is_float($v) || $v instanceof DateTimeInterface) {
                $unrecognised = true; // the model row holds numbers: the layout is not the one this reader knows
                break;
            }
        }

        $days = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
        $cols = $unrecognised ? ['cols' => [], 'models' => 0] : $this->bands($sheet, $label, $names, $qty, $merges[$n] ?? []);

        return ['label' => $label, 'ym' => $ym, 'year' => $year, 'month' => $month, 'mi' => $mi, 'days' => $days,
            'monthRow' => $n, 'cols' => $cols['cols'], 'cells' => [], 'a' => [], 'last' => 0, 'unrecognised' => $unrecognised, 'models' => $cols['models']];
    }

    /**
     * Which column belongs to which model. A name owns its merged range and the numbered columns
     * that keep growing after it (P-122); a numbered run with no name above it belongs to nobody.
     *
     * @param  array<int,mixed>  $names
     * @param  array<int,mixed>  $qty
     * @param  array<int,array{int,int}>  $merge  start col => [end row, end col] on the month row
     * @return array{cols:array<int,array{model:string,key:string,num:?int}>,models:int}
     */
    private function bands(string $sheet, string $label, array $names, array $qty, array $merge): array
    {
        $last = max(array_merge([0], array_keys($names), array_keys($qty)));
        $active = null;
        $owner = [];
        $num = [];
        $qtyOf = function (int $c) use ($qty): int {
            $q = isset($qty[$c]) ? trim((string) $qty[$c]) : '';

            return is_numeric($q) && (float) $q > 0 ? (int) $q : 0;
        };
        for ($c = 1; $c <= $last; $c++) {
            $name = isset($names[$c]) ? $this->clean((string) $names[$c]) : '';
            $q = $qtyOf($c);
            if ($name !== '') {
                if ($this->isMonth($name)) {
                    $this->note($sheet, $label, 'month-name-in-model-row', $c, 0, 0);
                    $active = null;

                    continue;
                }
                $active = ['model' => $name, 'last' => $q, 'end' => $merge[$c][1] ?? $c];
                $owner[$c] = $name;
                if ($q > 0) {
                    $num[$c] = $q;
                }

                continue;
            }
            if ($active !== null && $c <= $active['end']) {
                $owner[$c] = $active['model'];
                if ($q > 0) {
                    $num[$c] = $q;
                    $active['last'] = max($active['last'], $q);
                }

                continue;
            }
            if ($q > 0) {
                if ($active !== null && $q > $active['last']) {
                    if ($active['model'] !== null) {
                        $owner[$c] = $active['model'];
                        $num[$c] = $q;
                    }
                    $active['last'] = $q;
                } else {
                    $active = ['model' => null, 'last' => $q, 'end' => $c];
                }
            }
        }

        $perModel = [];
        foreach ($owner as $c => $m) {
            $perModel[$m][] = $c;
        }
        ksort($perModel, SORT_STRING);
        $cols = [];
        foreach ($perModel as $m => $list) {
            $width = count($list);
            $used = [];
            foreach ($list as $i => $c) {
                $key = isset($num[$c]) ? 'n'.$num[$c] : 'o'.($i + 1).'w'.$width;
                if (isset($used[$key])) {
                    $this->note($sheet, $label, 'duplicate-unit-number', $c, 0, 0);
                    $key = 'dup'.$c;
                }
                $used[$key] = true;
                $cols[$c] = ['model' => $m, 'key' => $key, 'num' => $num[$c] ?? null];
            }
        }

        return ['cols' => $cols, 'models' => count($perModel)];
    }

    /**
     * Cells are kept by OFFSET below the month row; the calendar day is settled in finish(), once the
     * day column (A) of the whole block has been seen.
     *
     * @param  array<string,mixed>  $block
     */
    private function dayRow(string $sheet, int $n, Row $row, mixed $a, array &$block): void
    {
        $off = $n - $block['monthRow'];
        if ($a instanceof DateTimeInterface) {
            $block['a'][$off] = (int) $a->format('j');
        } elseif (is_numeric($a) && (float) $a === (float) (int) $a && (int) $a >= 1 && (int) $a <= 31) {
            $block['a'][$off] = (int) $a;
        } elseif ($a !== null && $a !== '' && (! is_string($a) || $this->clean($a) !== '')) {
            $block['a'][$off] = -1; // something else in the day column: not a day number
        }
        $block['last'] = $off;
        foreach (array_keys($row->getCells()) as $i) {
            $i = (int) $i;
            if ($i === 0) {
                continue;
            }
            $kind = $this->classify($this->cell($sheet, $n, $row, $i, 'day'));
            if ($kind !== null) {
                $block['cells'][$i][$off] = $kind;
            }
        }
    }

    /**
     * The class of a day cell. The value is dropped here.
     *
     * @return array{k:string,code?:string,n?:?int}|null
     */
    private function classify(mixed $v): ?array
    {
        if ($v === null || $v === '' || $v === false) {
            return null;
        }
        if ($v instanceof DateTimeInterface) {
            return ['k' => 'other'];
        }
        if (is_int($v) || is_float($v)) {
            return ['k' => 'number', 'n' => $this->smallInt($v)];
        }
        if (! is_string($v)) {
            return ['k' => 'other'];
        }
        $t = $this->clean($v);
        if ($t === '') {
            return null;
        }
        if (is_numeric($t)) {
            return ['k' => 'number', 'n' => $this->smallInt((float) $t)];
        }
        $u = mb_strtoupper($t);
        if (isset(self::CODES[$u])) {
            return ['k' => 'code', 'code' => $u];
        }
        $folded = strtr($t, self::LOOKALIKE);
        if ($folded !== $t && isset(self::CODES[mb_strtoupper($folded)])) {
            return ['k' => 'lookalike'];
        }
        if (mb_strlen($t) <= 3 && preg_match('/^\p{L}+$/u', $t)) {
            return ['k' => 'short'];
        }

        return ['k' => 'text'];
    }

    /** A day-sized integer, or null: the only thing kept of a number, so a phone can never be kept. */
    private function smallInt(int|float $v): ?int
    {
        return $v >= 1 && $v <= 31 && (float) $v === (float) (int) $v ? (int) $v : null;
    }

    /**
     * @param  array<string,mixed>  $block
     * @param  array<int,array<int,array{int,int}>>  $merges
     */
    private function finish(string $sheet, array $block, array $merges, int $stoppedAtOff): void
    {
        $label = $block['label'];
        $unread = fn (string $why) => $this->blocks[] = ['sheet' => $sheet, 'block' => $label, 'read' => false, 'models' => $block['models'], 'units' => 0, 'ym' => $block['ym'], 'why' => $why];

        if ($block['unrecognised']) {
            $codes = 0;
            foreach ($block['cells'] as $byOff) {
                foreach ($byOff as $k) {
                    $codes += $k['k'] === 'code' ? 1 : 0;
                }
            }
            $this->note($sheet, $label, 'block-header-unrecognised', 0, 0, 0, 'legend-codes-in-day-cells='.$codes);
            $unread('header');

            return;
        }

        // The day column says which day each row is. One constant shift is read as it stands
        // (a block that starts on the 3rd); anything else means the rows cannot be trusted.
        // P-164: a row that holds no day cell at all decides nothing, so the column is judged by the
        // rows that carry data; the empty rows that disagree with it are named below (an owner
        // who stops filling a month leaves the template's own day column running past it). A block
        // with no day cell at all has nothing the column could misplace: it is read, and empty.
        $withData = [];
        foreach ($block['cells'] as $byOff) {
            foreach (array_keys($byOff) as $off) {
                $withData[$off] = true;
            }
        }
        $judged = array_intersect_key($block['a'] ?? [], $withData);
        if ($judged === [] && $withData !== []) {
            $judged = $block['a'] ?? [];
        }
        $shifts = [];
        foreach ($judged as $off => $day) {
            $shifts[$day === -1 ? 'x' : $day - $off] = true;
        }
        if (count($shifts) > 1 || isset($shifts['x']) || (count($shifts) === 1 && array_key_first($shifts) < 0)) {
            $this->note($sheet, $label, 'day-column-does-not-match-month', 0, 1, $block['days']);
            $unread('days');

            return;
        }
        $k = count($shifts) === 1 ? (int) array_key_first($shifts) : 0;
        if ($k > 0) {
            $this->note($sheet, $label, 'days-missing-before-first-row', 0, 1, $k);
        }
        $offDays = [];
        foreach (array_diff_key($block['a'] ?? [], $judged) as $off => $day) {
            if ($day !== $off + $k) {
                $offDays[] = $off + $k;
            }
        }
        if ($offDays !== []) {
            $this->note($sheet, $label, 'day-column-off-in-empty-rows', 0, min($offDays), max($offDays), 'rows-without-day-cells='.count($offDays));
        }
        $lastDay = ($stoppedAtOff > 0 ? $stoppedAtOff - 1 : ($block['last'] ?? 0)) + $k;
        if ($stoppedAtOff > 0 && $lastDay < $block['days']) {
            $this->note($sheet, $label, 'block-shorter-than-month', 0, $lastDay + 1, $block['days']);
        }

        // Day-index columns (a copy of the day numbers on the right): not data.
        $index = [];
        foreach ($block['cells'] as $c => $byOff) {
            if (isset($block['cols'][$c])) {
                continue;
            }
            $hits = 0;
            foreach ($byOff as $off => $cl) {
                $hits += ($cl['k'] === 'number' && ($cl['n'] ?? null) === $off + $k) ? 1 : 0;
            }
            if ($hits >= 3) {
                $index[$c] = true;
            }
        }

        $date = fn (int $d): string => sprintf('%s-%02d', $block['ym'], $d);
        foreach ($block['cells'] as $c => $byOff) {
            if (isset($index[$c])) {
                continue;
            }
            ksort($byOff);
            $owned = $block['cols'][$c] ?? null;
            foreach ($byOff as $off => $cl) {
                $d = $off + $k;
                if ($d < 1 || $d > $block['days']) {
                    $this->note($sheet, $label, 'cell-beyond-the-month', $c, 0, 0);

                    continue;
                }
                if ($cl['k'] === 'code') {
                    if ($owned === null) {
                        $this->note($sheet, $label, 'code-column-without-model', $c, $d, $d);

                        continue;
                    }
                    $unit = $owned['model']."\0".$owned['key'];
                    $this->events[$sheet][$unit][] = ['date' => $date($d), 'mi' => $block['mi'], 'code' => $cl['code'], 'block' => $label,
                        'col' => $c, 'model' => $owned['model'], 'num' => $owned['num'], 'unit_key' => $unit];

                    continue;
                }
                $this->note($sheet, $label, match ($cl['k']) {
                    'number' => 'number-not-a-code',
                    'text' => 'text-not-a-code',
                    'short' => 'short-token-outside-legend',
                    'lookalike' => 'latin-lookalike-of-a-code',
                    default => 'value-not-a-code',
                }, $c, $d, $d);
            }
        }

        // merges that reach into the day rows
        $first = $block['monthRow'] + 1;
        $lastRow = $block['monthRow'] + ($block['last'] ?? 0);
        foreach ($merges as $r1 => $byCol) {
            foreach ($byCol as $c1 => [$r2, $c2]) {
                if ($c1 === 0 || $r2 < $first || $r1 > $lastRow) {
                    continue;
                }
                $topLeft = $block['cells'][$c1][$r1 - $block['monthRow']] ?? null;
                $this->note($sheet, $label, 'merged-cells-in-day-rows', $c1, max(1, $r1 - $block['monthRow'] + $k), min($block['days'], $r2 - $block['monthRow'] + $k),
                    'width='.($c2 - $c1 + 1).($topLeft !== null && $topLeft['k'] === 'code' ? ',top-left-is-legend-code' : ''));
            }
        }

        $this->areas[] = ['sheet' => $sheet, 'label' => $label, 'first' => $first, 'last' => $lastRow, 'ym' => $block['ym'], 'k' => $k, 'monthRow' => $block['monthRow'],
            'cols' => array_map(fn ($o) => $o['model']."\0".$o['key'], $block['cols']), 'index' => $index];
        $this->blocks[] = ['sheet' => $sheet, 'block' => $label, 'read' => true, 'models' => $block['models'], 'units' => count($block['cols']), 'ym' => $block['ym'], 'why' => ''];
    }

    // ---------------------------------------------------------------- strips

    /**
     * One unit's coded days, in date order, become strips. A strip opens on УБ/ОБ/З/НП and closes
     * on С. A higher rung of the ladder (УБ, then ОБ, then З or НП) is the same booking moving
     * on; the same or a lower rung opens a new one and leaves the old one unclosed. A strip does
     * not cross a month for which the sheet has no block.
     *
     * @param  list<array<string,mixed>>  $events
     * @return list<array<string,mixed>>
     */
    private function chain(string $sheet, string $unitKey, array $events): array
    {
        usort($events, fn ($a, $b) => strcmp($a['date'], $b['date']) ?: strcmp($a['code'], $b['code']));
        $out = [];
        $open = null;
        $prev = null;
        $emit = function (array $s, bool $closed) use (&$out, $sheet): void {
            $out[] = ['sheet' => $sheet, 'block' => $s['block'], 'model' => $s['model'], 'unit' => $s['num'] === null ? '?' : (string) $s['num'],
                'unit_key' => $s['unit_key'], 'column' => $this->letter($s['col']), 'from' => $s['from'], 'to' => $s['to'],
                'codes' => implode('>', $s['codes']), 'closed' => $closed];
        };
        foreach ($events as $e) {
            if ($prev !== null && $prev['date'] === $e['date']) {
                $this->note($sheet, $e['block'], 'same-unit-day-twice', $e['col'], (int) substr($e['date'], 8, 2), (int) substr($e['date'], 8, 2));

                continue;
            }
            $prev = $e;
            if ($open !== null && $e['mi'] - $open['lastMi'] > 1) {
                $emit($open, false);
                $open = null;
            }
            if ($e['code'] === 'С') {
                if ($open === null) {
                    $this->note($sheet, $e['block'], 'closer-without-opener', $e['col'], (int) substr($e['date'], 8, 2), (int) substr($e['date'], 8, 2));

                    continue;
                }
                $open['codes'][] = 'С';
                $open['to'] = $e['date'];
                $emit($open, true);
                $open = null;

                continue;
            }
            $rank = self::CODES[$e['code']];
            if ($open !== null && $rank > $open['rank']) {
                $open['codes'][] = $e['code'];
                $open['rank'] = $rank;
                $open['to'] = $e['date'];
                $open['lastMi'] = $e['mi'];

                continue;
            }
            if ($open !== null) {
                $emit($open, false);
            }
            $open = ['block' => $e['block'], 'model' => $e['model'], 'num' => $e['num'], 'unit_key' => $unitKey, 'col' => $e['col'],
                'from' => $e['date'], 'to' => $e['date'], 'codes' => [$e['code']], 'rank' => $rank, 'lastMi' => $e['mi']];
        }
        if ($open !== null) {
            $emit($open, false);
        }

        return $out;
    }

    // ---------------------------------------------------------------- colour

    /**
     * Coloured day cells that no strip explains. Reads only the `r` and `s` attributes of the
     * cells in the day rows of unit columns; the cell values are not touched.
     *
     * With {@see self::withColourStrips()} the uncovered ones come back as strips with empty codes.
     *
     * @param  list<array<string,mixed>>  $strips
     * @return list<array<string,mixed>>
     */
    private function colourPass(string $path, array $strips): array
    {
        if ($this->areas === []) {
            return [];
        }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }
        $styles = $zip->getFromName('xl/styles.xml');
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        $zip->close();
        if ($styles === false || $workbook === false || $rels === false) {
            return [];
        }

        $found = [];
        $coloured = $this->colouredStyles($styles);
        $files = $this->sheetFiles($workbook, $rels);
        $covered = [];
        foreach ($strips as $s) {
            $covered[$s['sheet']][$s['unit_key']][] = [$s['from'], $s['to']];
        }

        $bySheet = [];
        foreach ($this->areas as $a) {
            $bySheet[$a['sheet']][] = $a;
        }
        foreach ($bySheet as $sheet => $areas) {
            if (! isset($files[$sheet])) {
                continue;
            }
            $xml = new XMLReader;
            if (! @$xml->open('zip://'.(realpath($path) ?: $path).'#'.$files[$sheet])) {
                continue;
            }
            while ($xml->read()) {
                if ($xml->nodeType !== XMLReader::ELEMENT || $xml->name !== 'c') {
                    continue;
                }
                $s = $xml->getAttribute('s');
                if ($s === null || ! isset($coloured[(int) $s])) {
                    continue;
                }
                if (! preg_match('/^([A-Z]+)(\d+)$/', (string) $xml->getAttribute('r'), $m)) {
                    continue;
                }
                $col = 0;
                foreach (str_split($m[1]) as $ch) {
                    $col = $col * 26 + ord($ch) - 64;
                }
                $col--;
                $row = (int) $m[2];
                foreach ($areas as $a) {
                    if ($row < $a['first'] || $row > $a['last'] || ! isset($a['cols'][$col]) || isset($a['index'][$col])) {
                        continue;
                    }
                    if ($row - $a['monthRow'] + $a['k'] > $this->daysIn($a['ym'])) {
                        continue;
                    }
                    $day = $row - $a['monthRow'] + $a['k'];
                    $date = sprintf('%s-%02d', $a['ym'], $day);
                    foreach ($covered[$sheet][$a['cols'][$col]] ?? [] as [$f, $t]) {
                        if ($date >= $f && $date <= $t) {
                            continue 2;
                        }
                    }
                    if ($this->colourStrips) {
                        $found[$sheet][$a['cols'][$col]][$date] = ['colour' => $coloured[(int) $s], 'col' => $col, 'block' => $a['label']];
                    } else {
                        $this->note($sheet, $a['label'], 'colour-without-code', $col, $day, $day, $coloured[(int) $s]);
                    }
                }
            }
            $xml->close();
        }

        return $this->dropEdgeMarks($this->colourRuns($found));
    }

    /**
     * P-164 (owner, 2026-10-09): a whole sheet filled on ONE day is the manager's mark of the day the Kyiv
     * point stopped working, not occupancy. The threshold is a number, not an impression: a one-day
     * strip of unknown kind is dropped when, in the same block on the same day, one-day strips of
     * unknown kind stand in at least EDGE_MARK_MIN units AND at least EDGE_MARK_SHARE of the block's
     * unit columns. Real rentals never reach it (the real unknown-kind strips of 2026 are 2 to 56
     * days long, none a single day). A dropped mark is named by coordinate (reason
     * `colour-marks-the-sheet-edge`), never silently lost. Strips with a code, longer runs and runs
     * that merely touch the day stay as they are.
     *
     * @param  list<array<string,mixed>>  $strips
     * @return list<array<string,mixed>>
     */
    private function dropEdgeMarks(array $strips): array
    {
        $units = [];
        foreach ($this->blocks as $b) {
            $units[$b['sheet']."\0".$b['block']] = $b['units'];
        }
        $perDay = [];
        foreach ($strips as $s) {
            if ($s['codes'] === '' && $s['from'] === $s['to']) {
                $k = $s['sheet']."\0".$s['block']."\0".$s['from'];
                $perDay[$k] = ($perDay[$k] ?? 0) + 1;
            }
        }
        $marks = [];
        foreach ($perDay as $key => $n) {
            [$sheet, $block, $date] = explode("\0", $key);
            $all = $units[$sheet."\0".$block] ?? 0;
            if ($n >= self::EDGE_MARK_MIN && $all > 0 && $n >= self::EDGE_MARK_SHARE * $all) {
                $marks[$key] = true;
                $this->note($sheet, $block, 'colour-marks-the-sheet-edge', 0, (int) substr($date, 8, 2), (int) substr($date, 8, 2), "one-day strips={$n} of units={$all}");
            }
        }

        return array_values(array_filter($strips, fn ($s) => ! ($s['codes'] === '' && $s['from'] === $s['to']
            && isset($marks[$s['sheet']."\0".$s['block']."\0".$s['from']]))));
    }

    /**
     * Consecutive coloured days of one unit and one colour are one strip. Its kind is unknown, so
     * `codes` is empty and it is not closed; nothing is guessed. Another colour starts another strip.
     *
     * @param  array<string,array<string,array<string,array{colour:string,col:int,block:string}>>>  $found
     * @return list<array<string,mixed>>
     */
    private function colourRuns(array $found): array
    {
        $out = [];
        foreach ($found as $sheet => $units) {
            foreach ($units as $unitKey => $days) {
                ksort($days, SORT_STRING);
                [$model, $key] = explode("\0", $unitKey, 2);
                $num = preg_match('/^n(\d+)$/', $key, $m) ? (string) (int) $m[1] : '?';
                $run = null;
                foreach ($days as $date => $d) {
                    if ($run !== null && $run['colour'] === $d['colour']
                        && (new DateTimeImmutable($run['to']))->modify('+1 day')->format('Y-m-d') === $date) {
                        $run['to'] = $date;

                        continue;
                    }
                    if ($run !== null) {
                        $out[] = $this->colourStrip($sheet, $model, $num, $unitKey, $run);
                    }
                    $run = ['colour' => $d['colour'], 'from' => $date, 'to' => $date, 'col' => $d['col'], 'block' => $d['block']];
                }
                if ($run !== null) {
                    $out[] = $this->colourStrip($sheet, $model, $num, $unitKey, $run);
                }
            }
        }

        return $out;
    }

    /** @param array{colour:string,from:string,to:string,col:int,block:string} $run */
    private function colourStrip(string $sheet, string $model, string $num, string $unitKey, array $run): array
    {
        return ['sheet' => $sheet, 'block' => $run['block'], 'model' => $model, 'unit' => $num, 'unit_key' => $unitKey,
            'column' => $this->letter($run['col']), 'from' => $run['from'], 'to' => $run['to'], 'codes' => '', 'closed' => false, 'colour' => $run['colour']];
    }

    /** @return array<int,string> xf index => colour, only for xfs with a real fill */
    private function colouredStyles(string $styles): array
    {
        $x = new SimpleXMLElement($styles);
        $fills = [];
        foreach ($x->fills->fill ?? [] as $f) {
            $p = $f->patternFill;
            $col = null;
            if ((string) $p['patternType'] === 'solid' && isset($p->fgColor)) {
                $c = $p->fgColor;
                if (isset($c['rgb'])) {
                    $rgb = strtoupper((string) $c['rgb']);
                    $rgb = strlen($rgb) === 6 ? 'FF'.$rgb : $rgb; // some writers leave the alpha byte out
                    $col = in_array($rgb, ['FFFFFFFF', '00FFFFFF'], true) ? null : $rgb;
                } elseif (isset($c['theme'])) {
                    $col = (string) $c['theme'] === '0' ? null : 'theme'.$c['theme'];
                } elseif (isset($c['indexed'])) {
                    $col = 'indexed'.$c['indexed'];
                }
            }
            $fills[] = $col;
        }
        $out = [];
        $i = 0;
        foreach ($x->cellXfs->xf ?? [] as $xf) { // the iterator's key is the element name, not the index
            $col = $fills[(int) $xf['fillId']] ?? null;
            if ($col !== null) {
                $out[$i] = $col;
            }
            $i++;
        }

        return $out;
    }

    /** @return array<string,string> sheet name => path inside the zip */
    private function sheetFiles(string $workbook, string $rels): array
    {
        $r = [];
        $rx = new SimpleXMLElement($rels);
        foreach ($rx->Relationship as $rel) {
            $r[(string) $rel['Id']] = 'xl/'.ltrim((string) $rel['Target'], '/');
        }
        $wb = new SimpleXMLElement($workbook);
        $out = [];
        foreach ($wb->sheets->sheet as $s) {
            $id = (string) $s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            if (isset($r[$id])) {
                $out[$this->clean((string) $s['name'])] = str_replace('xl/xl/', 'xl/', $r[$id]);
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------- unread

    private function note(string $sheet, string $block, string $reason, int $col, int $dayFrom, int $dayTo, string $detail = ''): void
    {
        $this->unread[$sheet][] = ['sheet' => $sheet, 'block' => $block, 'reason' => $reason, 'col' => $col, 'from' => $dayFrom, 'to' => $dayTo, 'detail' => $detail];
    }

    /**
     * One line per run of consecutive days in one column; sorted, so the file is stable.
     *
     * @return list<array<string,mixed>>
     */
    private function compress(): array
    {
        $all = [];
        foreach ($this->unread as $list) {
            foreach ($list as $e) {
                $all[] = $e;
            }
        }
        usort($all, fn ($a, $b) => strcmp($a['sheet'], $b['sheet']) ?: strcmp($a['block'], $b['block']) ?: strcmp($a['reason'], $b['reason'])
            ?: $a['col'] <=> $b['col'] ?: strcmp($a['detail'], $b['detail']) ?: $a['from'] <=> $b['from'] ?: $a['to'] <=> $b['to']);
        $out = [];
        foreach ($all as $e) {
            $k = count($out) - 1;
            if ($k >= 0 && $out[$k]['sheet'] === $e['sheet'] && $out[$k]['block'] === $e['block'] && $out[$k]['reason'] === $e['reason']
                && $out[$k]['col'] === $e['col'] && $out[$k]['detail'] === $e['detail'] && $e['from'] === $out[$k]['to'] + 1 && $e['from'] > 0) {
                $out[$k]['to'] = $e['to'];
                $out[$k]['cells'] += 1;

                continue;
            }
            $e['cells'] = 1;
            $out[] = $e;
        }
        foreach ($out as &$o) {
            $o['column'] = $o['col'] > 0 ? $this->letter($o['col']) : '';
            unset($o['col']);
        }

        return $out;
    }

    // ---------------------------------------------------------------- cells

    /**
     * @param  list<string>  $refs
     * @return array<int,array<int,array{int,int}>>
     */
    private function mergeIndex(array $refs): array
    {
        $out = [];
        foreach ($refs as $ref) {
            if (! preg_match('/^([A-Z]+)(\d+):([A-Z]+)(\d+)$/', (string) $ref, $m)) {
                continue;
            }
            $c = fn (string $s): int => array_reduce(str_split($s), fn ($n, $ch) => $n * 26 + ord($ch) - 64, 0) - 1;
            $out[(int) $m[2]][$c($m[1])] = [(int) $m[4], $c($m[3])];
        }
        ksort($out);

        return $out;
    }

    private function isHeaderLike(mixed $a): bool
    {
        if ($a === null || $a === '' || $a instanceof DateTimeInterface) {
            return false;
        }
        if (is_int($a) || is_float($a)) {
            return $a >= 1000; // a year; day numbers are 1..31
        }
        $t = $this->norm($a);

        return $t === self::MARKER || $t === self::QUANTITY_MARKER || $this->isMonth($t) || (bool) preg_match('/^\d{4}(\.0)?$/', $t);
    }

    /** @return array<int,mixed> */
    private function cells(string $sheet, int $n, Row $row, string $phase): array
    {
        $out = [];
        foreach (array_keys($row->getCells()) as $i) {
            $out[(int) $i] = $this->cell($sheet, $n, $row, (int) $i, $phase);
        }

        return $out;
    }

    /** The single access point for cell values; everything read is logged. */
    private function cell(string $sheet, int $rowNo, Row $row, int $col, string $phase): mixed
    {
        $this->log[] = [$sheet, $rowNo, $col, $phase];
        $c = $row->getCellAtIndex($col);
        if ($c instanceof FormulaCell) {
            return $c->getComputedValue(); // the value, never the formula text
        }
        $v = $c?->getValue();

        return is_string($v) && str_starts_with(trim($v), '=') ? null : $v;
    }

    private function daysIn(string $ym): int
    {
        return (int) (new DateTimeImmutable($ym.'-01'))->format('t');
    }

    private function letter(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26).$s;
        }

        return $s;
    }

    private function isMonth(mixed $v): bool
    {
        if ($v instanceof DateTimeInterface) {
            return true;
        }
        if ($v === null || is_int($v) || is_float($v)) {
            return false;
        }

        return (bool) preg_match('/^('.implode('|', self::MONTHS).')(\s+\d{4})?$/u', $this->norm($v));
    }

    private function norm(mixed $v): string
    {
        return mb_strtolower($this->clean($v instanceof DateTimeInterface || $v === null ? '' : (string) $v));
    }

    private function clean(string $s): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $s));
    }
}
