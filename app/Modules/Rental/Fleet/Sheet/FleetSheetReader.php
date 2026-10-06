<?php

namespace App\Modules\Rental\Fleet\Sheet;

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

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $name = $this->clean((string) $sheet->getName());
                $s = $this->readSheet($name, $sheet->getRowIterator(), $agg, $unreadBlocks, $dropped, $warnings);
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
        $unnumbered = [];
        foreach ($agg as $a) {
            if ($a['units'] > $a['highest'] && $a['units'] > 0) {
                $warnings[] = "FINAL COUNT OVER NUMBER: {$a['sheet']} / {$a['model']}: units {$a['units']}, highest 'Кол-во' number in that block {$a['highest']}";
            }
        }
        foreach ($agg as $a) {
            if ($a['units'] === 0) {
                $unnumbered[] = "{$a['sheet']} / {$a['model']} ({$a['blocks']} blocks)";

                continue;
            }
            $rows[] = ['sheet' => $a['sheet'], 'group' => $a['group'], 'model' => $a['model'], 'units' => $a['units'],
                'blocks' => $a['blocks'], 'first' => $a['first'], 'last' => $a['last']];
            $sheets[$a['sheet']]['models']++;
            $sheets[$a['sheet']]['units'] += $a['units'];
        }
        usort($rows, fn ($x, $y) => strcmp($x['sheet'], $y['sheet']) ?: strcmp($x['group'], $y['group']) ?: strcmp($x['model'], $y['model']));
        sort($unreadSheets, SORT_STRING);
        sort($notCalendar, SORT_STRING);
        ksort($sheets, SORT_STRING);

        return new FleetSheetResult($rows, $sheets, $unreadSheets, $unreadBlocks, $dropped, $notCalendar, $warnings, $unnumbered);
    }

    /**
     * A block is recognised by the pair "Кол-во" row + month row right below it; the
     * "Общее кол-во" marker above is optional (the July 2026 block has none). A marker or a
     * "Кол-во" row that does not lead to such a pair is reported as an unread block.
     *
     * @param  iterable<Row>  $rowIterator
     * @return array{read:int,unread:int,qtyRows:int,markers:int}
     */
    private function readSheet(string $sheet, iterable $rowIterator, array &$agg, array &$unreadBlocks, array &$dropped, array &$warnings): array
    {
        $read = 0;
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
            $a = $this->norm($this->cell($sheet, $n, $row, 0, 'scan'));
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
            $block = $this->readHeader($sheet, $label, $groupRow, $item, $monthRow, $unreadBlocks, $dropped, $warnings);
            $prev = $monthRow;
            if ($block === null) {
                $unreadBlocks[] = "{$sheet} / row {$n}: model row holds numbers instead of names";
                $unread++;

                continue;
            }
            $read++;
            foreach ($block as $model => $b) {
                $key = $sheet."\0".$model;
                if (! isset($agg[$key])) {
                    $agg[$key] = ['sheet' => $sheet, 'group' => $b['group'], 'model' => $model, 'units' => $b['units'], 'highest' => $b['highest'],
                        'blocks' => 1, 'first' => $label, 'last' => $label];

                    continue;
                }
                $agg[$key]['blocks']++;
                $agg[$key]['last'] = $label;
                if ($b['units'] > $agg[$key]['units']) { // maximum over blocks, not the last block
                    $agg[$key]['units'] = $b['units'];
                    $agg[$key]['group'] = $b['group'];
                    $agg[$key]['highest'] = $b['highest'];
                }
            }
        }
        $flushMarker("marker 'Общее кол-во' without a 'Кол-во' row below it");

        return ['read' => $read, 'unread' => $unread, 'qtyRows' => $qtyRows, 'markers' => $markers];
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
     * @return array<string,array{group:string,units:int,highest:int}>|null  null when the model row is not names
     */
    private function readHeader(string $sheet, string $label, ?array $groupRow, array $qtyRow, array $monthRow, array &$unreadBlocks, array &$dropped, array &$warnings): ?array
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
        $curModel = null;
        $curGroup = '';
        $lastCol = max(array_merge([0], array_keys($models), array_keys($qty), array_keys($groups)));
        $groupAt = '';
        $max = [];
        for ($c = 1; $c <= $lastCol; $c++) {
            if (isset($groups[$c]) && $this->clean((string) $groups[$c]) !== '') {
                $groupAt = $this->clean((string) $groups[$c]);
            }
            $m = isset($models[$c]) ? $this->clean((string) $models[$c]) : '';
            if ($m !== '') {
                if ($this->isMonth($m)) {
                    $dropped[] = "{$sheet} / {$label}: {$m}";
                    $curModel = null;
                } else {
                    $curModel = $m;
                    $curGroup = $groupAt;
                    $out[$m] ??= ['group' => $curGroup, 'units' => 0, 'highest' => 0];
                }
            }
            $q = isset($qty[$c]) ? trim((string) $qty[$c]) : '';
            // A unit is a positive number in 'Кол-во'; a formula that cached nothing reads as 0 or empty and is no unit.
            if ($curModel !== null && is_numeric($q) && (float) $q > 0) {
                $out[$curModel]['units']++;
                $max[$curModel] = max($max[$curModel] ?? 0, (int) $q);
            }
        }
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
        if ($c instanceof \OpenSpout\Common\Entity\Cell\FormulaCell) {
            return $c->getComputedValue(); // the value, never the formula text
        }
        $v = $c?->getValue();

        return is_string($v) && str_starts_with(trim($v), '=') ? null : $v;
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
