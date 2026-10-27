<?php

namespace App\Modules\Rental\Fleet\Sheet;

// P-512: openspout is OUR dependency, declared in composer.json, not one that arrives with
// filament/actions. It stays for THIS reader only: the supplier price lists come in four
// formats and openspout reads two of them (no .xls/BIFF8, no YML), so those keep their own
// readers (P-486). One library for half the formats plus our own for the rest would be two
// mechanisms instead of one.
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;

/**
 * P-122: reads the owner's rental spreadsheet into a fleet proposal.
 *
 * Calendar sheets are a stack of monthly blocks:
 *   "Общее кол-во" row, group row, "Кол-во" row, month row (model names), then day rows.
 * Header rows are FOUND by their markers in column A, not assumed by offset. A block whose
 * header is not recognised is reported as unread; nothing is guessed.
 *
 * PRIVACY BOUNDARY. Day cells carry customers' phone numbers. Below the month row the
 * reader looks ONLY at column A, and only to compare it with the block marker. Every cell
 * access goes through {@see self::cell()}, which logs it in {@see self::accessLog()}; the
 * test suite asserts that no row after a block's month row is ever accessed beyond column 0.
 *
 * P-124. Sheets with no "Кол-во" row (backpacks, sleeping bags ...) give model NAMES with an
 * UNKNOWN quantity (null, written as an empty TSV field; never 0, which would claim "none").
 * Their month row is found by a month name in column A, and only on known calendar sheets.
 * A numbered column with no name above it is never given to a neighbour: it is reported as an
 * anonymous run. Unit counts are never derived from the width of a name's band.
 *
 * P-125. Zero and empty are different statements. On a sheet WITH a "Кол-во" row a named model
 * with no numbered column has quantity 0: the sheet can count and allotted no places. On a sheet
 * without that row the quantity stays empty (null): the sheet cannot say. Zero is never put on
 * a sheet that cannot count. Names are not filtered by content: that is done downstream (P-123).
 */
final class FleetSheetReader
{
    private const MARKER = 'общее кол-во';

    private const QUANTITY_MARKER = 'кол-во';

    /** How many rows after the marker may hold the header (group, quantity, month + slack). */
    private const HEADER_WINDOW = 4;

    private const MONTHS = [
        'январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь',
        'січень', 'лютий', 'березень', 'квітень', 'травень', 'червень', 'липень', 'серпень', 'вересень', 'жовтень', 'листопад', 'грудень',
    ];

    /** Sheets that are known calendars even when their markers are not found. */
    private const KNOWN_CALENDARS = [
        'Палатки', 'Рюкзаки', 'Спальники', 'Коврики', 'Остальное', 'Снегоступы лыжи', 'лыжи беговые', 'шлемы',
    ];

    /**
     * Calendar sheets whose header row describes single items, not models. Owner's decision
     * (P-125), made for these sheets one by one; NOT derived from what the cells look like.
     * Such a sheet is named in the output and gives no rows; its cells are not read at all.
     */
    private const ITEM_DESCRIPTION_SHEETS = [
        'шлемы' => 'header row describes single items (colour, size, sometimes a brand), not models; owner decision P-125',
    ];

    /** @var list<array{string,int,int,string}> */
    private array $log = [];

    /** @return list<array{string,int,int,string}> [sheet, 1-based row, column index, phase] */
    public function accessLog(): array
    {
        return $this->log;
    }

    public function read(string $path): FleetSheetResult
    {
        $this->log = [];
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("File not found or unreadable: {$path}");
        }
        $head = (string) file_get_contents($path, false, null, 0, 4);
        if (! str_starts_with($head, "PK\x03\x04")) {
            throw new RuntimeException('Not an xlsx file (no zip signature): '.$path);
        }

        $reader = new Reader(new Options);
        try {
            $reader->open($path);
        } catch (\Throwable $e) {
            throw new RuntimeException('Cannot open as xlsx: '.$e->getMessage(), 0, $e);
        }

        // key sheet\0model => aggregate
        $agg = [];
        $sheets = [];
        $unreadSheets = [];
        $unreadBlocks = [];
        $dropped = [];
        $notCalendar = [];
        $warnings = [];
        $anonymous = [];
        $itemSheets = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $name = $this->clean((string) $sheet->getName());
                if (isset(self::ITEM_DESCRIPTION_SHEETS[$name])) {
                    $itemSheets[] = "{$name}: ".self::ITEM_DESCRIPTION_SHEETS[$name];

                    continue;
                }
                $s = $this->readSheet($name, $sheet->getRowIterator(), $agg, $unreadBlocks, $dropped, $warnings, $anonymous, in_array($name, self::KNOWN_CALENDARS, true));
                $known = in_array($name, self::KNOWN_CALENDARS, true);
                if ($s['markers'] === 0 && $s['qtyRows'] === 0 && ! $known) {
                    $notCalendar[] = $name;

                    continue;
                }
                if ($s['read'] === 0 && $s['unread'] === 0) {
                    $unreadBlocks[] = "{$name}: no 'Общее кол-во' marker and no 'Кол-во' row found, layout not recognised";
                    $s['unread'] = 1;
                }
                if ($s['read'] === 0) {
                    $unreadSheets[] = $name;
                }
                $sheets[$name] = ['models' => 0, 'units' => 0, 'blocksRead' => $s['read'], 'blocksUnread' => $s['unread']];
            }
        } finally {
            $reader->close();
        }

        $rows = [];
        foreach ($agg as $a) {
            if ($a['units'] !== null && $a['units'] > $a['highest'] && $a['units'] > 0) {
                $warnings[] = "FINAL COUNT OVER NUMBER: {$a['sheet']} / {$a['model']}: units {$a['units']}, highest 'Кол-во' number in that block {$a['highest']}";
            }
        }
        foreach ($agg as $a) {
            $rows[] = ['sheet' => $a['sheet'], 'group' => $a['group'], 'model' => $a['model'], 'units' => $a['units'],
                'blocks' => $a['blocks'], 'first' => $a['first'], 'last' => $a['last']];
            $sheets[$a['sheet']]['models']++;
            if ($a['units'] === null) {
                $sheets[$a['sheet']]['units'] = null; // the sheet does not state quantities
            } elseif ($sheets[$a['sheet']]['units'] !== null) {
                $sheets[$a['sheet']]['units'] += $a['units'];
            }
        }
        usort($rows, fn ($x, $y) => strcmp($x['sheet'], $y['sheet']) ?: strcmp($x['group'], $y['group']) ?: strcmp($x['model'], $y['model']));
        sort($unreadSheets, SORT_STRING);
        sort($notCalendar, SORT_STRING);
        sort($itemSheets, SORT_STRING);
        ksort($sheets, SORT_STRING);

        return new FleetSheetResult($rows, $sheets, $unreadSheets, $unreadBlocks, $dropped, $notCalendar, $warnings, $anonymous, $itemSheets);
    }

    /**
     * A block is recognised by the pair "Кол-во" row + month row right below it; the
     * "Общее кол-во" marker above is optional (the July 2026 block has none). A marker or a
     * "Кол-во" row that does not lead to such a pair is reported as an unread block.
     *
     * @param  iterable<Row>  $rowIterator
     * @return array{read:int,unread:int,qtyRows:int,markers:int}
     */
    private function readSheet(string $sheet, iterable $rowIterator, array &$agg, array &$unreadBlocks, array &$dropped, array &$warnings, array &$anonymous, bool $known): array
    {
        $read = 0;
        $candidates = []; // month rows met outside a "Кол-во" block: used only when the sheet has no such row
        $lastYear = '';
        $unread = 0;
        $qtyRows = 0;
        $markers = 0;
        $rowNo = 0;
        $pending = [];
        $iter = (function () use ($rowIterator) {
            foreach ($rowIterator as $row) {
                yield $row;
            }
        })();
        $next = function () use (&$pending, $iter, &$rowNo): ?array {
            if ($pending !== []) {
                return array_shift($pending);
            }
            if (! $iter->valid()) {
                return null;
            }
            $row = $iter->current();
            $iter->next();
            $rowNo++;

            return [$rowNo, $row];
        };

        $prev = null;
        $markerRow = null; // row number of a marker still waiting for its "Кол-во"
        $flushMarker = function (string $why) use (&$markerRow, &$unread, &$unreadBlocks, $sheet): void {
            if ($markerRow !== null) {
                $unreadBlocks[] = "{$sheet} / row {$markerRow}: {$why}";
                $unread++;
                $markerRow = null;
            }
        };

        while (($item = $next()) !== null) {
            [$n, $row] = $item;
            $rawA = $this->cell($sheet, $n, $row, 0, 'scan');
            $a = $this->norm($rawA);
            if (preg_match('/^\d{4}(\.0)?$/', trim((string) ($rawA instanceof \DateTimeInterface ? '' : $rawA)))) {
                $lastYear = substr(trim((string) $rawA), 0, 4);
            } elseif ($a !== '' && $this->isMonth($a)) {
                $candidates[] = [$n, $row, $lastYear];
            }
            if ($markerRow !== null && $n - $markerRow > self::HEADER_WINDOW) {
                $flushMarker("marker 'Общее кол-во' without a 'Кол-во' row below it");
            }
            if ($a === self::MARKER) {
                $flushMarker("marker 'Общее кол-во' without a 'Кол-во' row below it");
                $markers++;
                $markerRow = $n;
                $prev = $item;

                continue;
            }
            if ($a !== self::QUANTITY_MARKER) {
                $prev = $item;

                continue;
            }

            // A "Кол-во" row: the month row must follow within two rows.
            $qtyRows++;
            $markerRow = null;
            $taken = [];
            $monthRow = null;
            for ($i = 0; $i < 2; $i++) {
                $cand = $next();
                if ($cand === null) {
                    break;
                }
                $taken[] = $cand;
                if ($this->isMonth($this->cell($sheet, $cand[0], $cand[1], 0, 'header'))) {
                    $monthRow = $cand;
                    break;
                }
            }
            if ($monthRow === null) {
                $unreadBlocks[] = "{$sheet} / row {$n}: 'Кол-во' row is not followed by a month row";
                $unread++;
                $pending = array_merge($taken, $pending);
                $prev = $item;

                continue;
            }

            $groupRow = $prev !== null && $prev[0] === $n - 1 ? $prev : null;
            $year = $groupRow ? $this->yearOf($this->cell($sheet, $groupRow[0], $groupRow[1], 0, 'header')) : '';
            $month = $this->labelOf($this->cell($sheet, $monthRow[0], $monthRow[1], 0, 'header'));
            $label = '#'.($read + 1).' '.$month.($year !== '' ? ' '.$year : '');
            $block = $this->readHeader($sheet, $label, $groupRow, $item, $monthRow, $dropped, $warnings, $anonymous);
            $prev = $monthRow;
            if ($block === null) {
                $unreadBlocks[] = "{$sheet} / row {$n}: model row holds numbers instead of names";
                $unread++;

                continue;
            }
            $read++;
            $this->merge($agg, $sheet, $label, $block);
        }
        $flushMarker("marker 'Общее кол-во' without a 'Кол-во' row below it");

        if ($known && $markers === 0 && $qtyRows === 0) {
            foreach ($candidates as [$n, $row, $year]) {
                $month = $this->labelOf($this->cell($sheet, $n, $row, 0, 'header'));
                $label = '#'.($read + 1).' '.$month.($year !== '' ? ' '.$year : '');
                $block = $this->readNames($sheet, $label, [$n, $row], $dropped);
                if ($block === null) {
                    $unreadBlocks[] = "{$sheet} / row {$n}: model row holds numbers instead of names";
                    $unread++;

                    continue;
                }
                $read++;
                $this->merge($agg, $sheet, $label, $block);
            }
        }

        return ['read' => $read, 'unread' => $unread, 'qtyRows' => $qtyRows, 'markers' => $markers];
    }

    /** @param array<string,array{group:string,units:?int,highest:int}> $block */
    private function merge(array &$agg, string $sheet, string $label, array $block): void
    {
        foreach ($block as $model => $b) {
            $key = $sheet."\0".$model;
            if (! isset($agg[$key])) {
                $agg[$key] = ['sheet' => $sheet, 'group' => $b['group'], 'model' => $model, 'units' => $b['units'], 'highest' => $b['highest'],
                    'blocks' => 1, 'first' => $label, 'last' => $label];

                continue;
            }
            $agg[$key]['blocks']++;
            $agg[$key]['last'] = $label;
            if ($b['units'] !== null && $b['units'] > ($agg[$key]['units'] ?? -1)) { // maximum over blocks, not the last block
                $agg[$key]['units'] = $b['units'];
                $agg[$key]['group'] = $b['group'];
                $agg[$key]['highest'] = $b['highest'];
            }
        }
    }

    /**
     * Names from a month row of a sheet that has no "Кол-во" row. Quantity is unknown (null).
     *
     * @param  array{int,Row}  $monthRow
     * @return array<string,array{group:string,units:?int,highest:int}>|null null when the row holds numbers
     */
    private function readNames(string $sheet, string $label, array $monthRow, array &$dropped): ?array
    {
        $models = $this->cells($sheet, $monthRow, 'header');
        unset($models[0]);
        foreach ($models as $v) {
            if (is_int($v) || is_float($v) || $v instanceof \DateTimeInterface) {
                return null;
            }
        }
        $out = [];
        foreach ($models as $v) {
            $m = $this->clean((string) $v);
            if ($m === '') {
                continue;
            }
            if ($this->isMonth($m)) {
                $dropped[] = "{$sheet} / {$label}: {$m}";

                continue;
            }
            $out[$m] ??= ['group' => '', 'units' => null, 'highest' => 0];
        }

        return $out;
    }

    private function yearOf(mixed $v): string
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y');
        }
        $t = $this->clean((string) $v);

        return preg_match('/^\d{4}(\.0)?$/', $t) ? substr($t, 0, 4) : '';
    }

    /**
     * @param  array{int,Row}|null  $groupRow
     * @param  array{int,Row}  $qtyRow
     * @param  array{int,Row}  $monthRow
     * @return array<string,array{group:string,units:int,highest:int}>|null null when the model row is not names
     */
    private function readHeader(string $sheet, string $label, ?array $groupRow, array $qtyRow, array $monthRow, array &$dropped, array &$warnings, array &$anonymous): ?array
    {
        $models = $this->cells($sheet, $monthRow, 'header');
        $groups = $groupRow ? $this->cells($sheet, $groupRow, 'header') : [];
        $qty = $this->cells($sheet, $qtyRow, 'header');
        unset($models[0], $groups[0], $qty[0]);

        foreach ($models as $v) {
            if (is_int($v) || is_float($v) || $v instanceof \DateTimeInterface) {
                return null;
            }
        }

        $out = [];
        $active = null; // the run a numbered column may continue: ['model' => name|null, 'last' => int]
        $curGroup = '';
        $lastCol = max(array_merge([0], array_keys($models), array_keys($qty), array_keys($groups)));
        $groupAt = '';
        $max = [];
        $anon = null; // the anonymous run being collected
        $closeAnon = function () use (&$anon, &$anonymous, $sheet, $label): void {
            if ($anon !== null) {
                $cols = $anon['from'] === $anon['to'] ? $anon['from'] : $anon['from'].'-'.$anon['to'];
                $nums = $anon['first'] === $anon['last'] ? (string) $anon['first'] : $anon['first'].'-'.$anon['last'];
                $anonymous[] = "{$sheet} / {$label} / column {$cols} (number {$nums}, {$anon['count']} numbered columns)";
                $anon = null;
            }
        };
        for ($c = 1; $c <= $lastCol; $c++) {
            if (isset($groups[$c]) && $this->clean((string) $groups[$c]) !== '') {
                $groupAt = $this->clean((string) $groups[$c]);
            }
            $m = isset($models[$c]) ? $this->clean((string) $models[$c]) : '';
            $named = false;
            if ($m !== '') {
                $closeAnon();
                if ($this->isMonth($m)) {
                    $dropped[] = "{$sheet} / {$label}: {$m}";
                    $active = null;
                } else {
                    $named = true;
                    $curGroup = $groupAt;
                    $out[$m] ??= ['group' => $curGroup, 'units' => 0, 'highest' => 0];
                    $active = ['model' => $m, 'last' => 0];
                }
            }
            $q = isset($qty[$c]) ? trim((string) $qty[$c]) : '';
            // A unit is a positive number in 'Кол-во'; a formula that cached nothing reads as 0 or empty and is no unit.
            if (! is_numeric($q) || (float) $q <= 0) {
                continue;
            }
            $num = (int) $q;
            if ($named) {
                $out[$active['model']]['units']++;
                $max[$active['model']] = max($max[$active['model']] ?? 0, $num);
                $active['last'] = $num;
            } elseif ($active !== null && $num > $active['last']) { // numbering keeps growing: same run
                if ($active['model'] !== null) {
                    $out[$active['model']]['units']++;
                    $max[$active['model']] = max($max[$active['model']] ?? 0, $num);
                } else {
                    $anon['to'] = $this->letter($c);
                    $anon['last'] = $num;
                    $anon['count']++;
                }
                $active['last'] = $num;
            } else { // numbering restarted and there is no name above: nobody's column
                $closeAnon();
                $anon = ['from' => $this->letter($c), 'to' => $this->letter($c), 'first' => $num, 'last' => $num, 'count' => 1];
                $active = ['model' => null, 'last' => $num];
            }
        }
        $closeAnon();
        foreach ($max as $m => $mx) {
            $out[$m]['highest'] = $mx;
            if ($mx !== $out[$m]['units']) {
                $warnings[] = "{$sheet} / {$label} / {$m}: counted {$out[$m]['units']} columns, highest number in 'Кол-во' is {$mx}";
            }
        }

        return $out;
    }

    /** @param  array{int,Row}  $item  @return array<int,mixed> */
    private function cells(string $sheet, array $item, string $phase): array
    {
        $out = [];
        foreach (array_keys($item[1]->getCells()) as $i) {
            $out[$i] = $this->cell($sheet, $item[0], $item[1], (int) $i, $phase);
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

    /** Spreadsheet column letters for a 0-based index: 0 = A, 26 = AA. */
    private function letter(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - $m - 1, 26)) {
            $m = ($i - 1) % 26;
            $s = chr(65 + $m).$s;
        }

        return $s;
    }

    private function labelOf(mixed $v): string
    {
        return $v instanceof \DateTimeInterface ? $v->format('Y-m') : $this->clean((string) $v);
    }

    private function isMonth(mixed $v): bool
    {
        if ($v instanceof \DateTimeInterface) {
            return true;
        }
        $t = $this->norm($v);

        return (bool) preg_match('/^('.implode('|', self::MONTHS).')(\s+\d{4})?$/u', $t);
    }

    private function norm(mixed $v): string
    {
        return mb_strtolower($this->clean($v instanceof \DateTimeInterface ? '' : (string) $v));
    }

    private function clean(string $s): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $s));
    }
}
