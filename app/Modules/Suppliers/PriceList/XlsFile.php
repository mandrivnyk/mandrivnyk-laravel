<?php

namespace App\Modules\Suppliers\PriceList;

/**
 * P-486: the old .xls (OLE2 / BIFF8) reader, carried over from `shopStocksyncXls` (384 lines, two of
 * them Webasyst's). It exists because some suppliers still send price lists and barcode references in
 * .xls, and no library may be added (ADR 0019, ADR 0033).
 *
 * The interface is {@see XlsxFile}'s: cells as strings, index = column number (A = 0), gaps filled ''.
 */
class XlsFile implements Sheet
{
    private string $data;

    /** @var list<array{0: int, 1: string, 2: int}>|null BIFF records: type, data, position */
    private ?array $records = null;

    /** @var list<string>|null the shared string table */
    private ?array $sst = null;

    /** @var list<array{name: string, offset: int}>|null */
    private ?array $sheets = null;

    public function __construct(string $path)
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new PriceListException('Файл не знайдено або немає прав на читання: '.$path);
        }
        $raw = (string) file_get_contents($path);
        if (substr($raw, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            throw new PriceListException('Це не файл .xls (немає сигнатури OLE2).');
        }
        $this->data = $this->readWorkbookStream($raw);
    }

    public function sheetNames(): array
    {
        $this->parseStructure();

        return array_map(fn (array $sheet): string => $sheet['name'], $this->sheets);
    }

    public function readSheet(int $index = 0, int $maxRows = 0): array
    {
        $this->parseStructure();
        if (! isset($this->sheets[$index])) {
            throw new PriceListException('В файлі немає аркуша №'.($index + 1).'.');
        }
        $rows = [];
        $started = false;
        foreach ($this->records as [$type, $data, $position]) {
            if (! $started) {
                if ($type === 0x0809 && $position === $this->sheets[$index]['offset']) {
                    $started = true;
                }

                continue;
            }
            if ($type === 0x000A) { // the sheet's EOF
                break;
            }
            $this->cell($type, $data, $rows);
            if ($maxRows > 0 && count($rows) > $maxRows) {
                break;
            }
        }

        return $this->normalizeRows($rows);
    }

    /** @param  array<int, array<int, string>>  $rows */
    private function cell(int $type, string $data, array &$rows): void
    {
        if ($type === 0x00FD) { // LABELSST
            $r = $this->u16($data, 0);
            $c = $this->u16($data, 2);
            $index = $this->u32($data, 6);
            $rows[$r][$c] = $this->sst[$index] ?? '';
        } elseif ($type === 0x0203) { // NUMBER
            $r = $this->u16($data, 0);
            $c = $this->u16($data, 2);
            $rows[$r][$c] = self::num(unpack('d', substr($data, 6, 8))[1]);
        } elseif ($type === 0x027E) { // RK
            $r = $this->u16($data, 0);
            $c = $this->u16($data, 2);
            $rows[$r][$c] = self::num(self::rk($this->u32($data, 6)));
        } elseif ($type === 0x00BD) { // MULRK
            $r = $this->u16($data, 0);
            $first = $this->u16($data, 2);
            $count = (int) ((strlen($data) - 6) / 6);
            for ($i = 0; $i < $count; $i++) {
                $rows[$r][$first + $i] = self::num(self::rk($this->u32($data, 4 + $i * 6 + 2)));
            }
        } elseif ($type === 0x0204) { // LABEL (inline unicode)
            $r = $this->u16($data, 0);
            $c = $this->u16($data, 2);
            $length = $this->u16($data, 6);
            $flags = ord($data[8]);
            $chars = substr($data, 9);
            $rows[$r][$c] = ($flags & 1)
                ? $this->utf16($chars, $length)
                : $this->cp1251(substr($chars, 0, $length));
        }
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     * @return array<int, array<int, string>>
     */
    private function normalizeRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        ksort($rows);
        $last = max(array_keys($rows));
        $result = [];
        for ($i = 0; $i <= $last; $i++) {
            if (! isset($rows[$i])) {
                $result[$i] = [];

                continue;
            }
            $cells = $rows[$i];
            $lastCell = max(array_keys($cells));
            $line = [];
            for ($c = 0; $c <= $lastCell; $c++) {
                $line[$c] = isset($cells[$c]) ? trim((string) $cells[$c]) : '';
            }
            $result[$i] = $line;
        }

        return $result;
    }

    private function parseStructure(): void
    {
        if ($this->records !== null) {
            return;
        }
        $this->records = [];
        $position = 0;
        $length = strlen($this->data);
        while ($position + 4 <= $length) {
            $type = $this->u16($this->data, $position);
            $size = $this->u16($this->data, $position + 2);
            $this->records[] = [$type, substr($this->data, $position + 4, $size), $position];
            $position += 4 + $size;
        }
        $this->parseSst();
        $this->parseBoundSheets();
    }

    private function parseBoundSheets(): void
    {
        $this->sheets = [];
        foreach ($this->records as $record) {
            if ($record[0] !== 0x0085) { // BOUNDSHEET
                continue;
            }
            $data = $record[1];
            $offset = $this->u32($data, 0);
            $length = ord($data[6]);
            $flags = ord($data[7]);
            $name = ($flags & 1) ? $this->utf16(substr($data, 8), $length) : $this->cp1251(substr($data, 8, $length));
            $this->sheets[] = ['name' => $name, 'offset' => $offset];
        }
        if ($this->sheets === []) {
            // No BOUNDSHEET: take the first BOF after the global one.
            $seen = 0;
            foreach ($this->records as $record) {
                if ($record[0] === 0x0809) {
                    $seen++;
                    if ($seen === 2) {
                        $this->sheets[] = ['name' => 'Sheet1', 'offset' => $record[2]];
                        break;
                    }
                }
            }
        }
    }

    private function parseSst(): void
    {
        $this->sst = [];
        $count = count($this->records);
        for ($i = 0; $i < $count; $i++) {
            if ($this->records[$i][0] !== 0x00FC) { // SST
                continue;
            }
            $blocks = [$this->records[$i][1]];
            for ($j = $i + 1; $j < $count && $this->records[$j][0] === 0x003C; $j++) {
                $blocks[] = $this->records[$j][1];
            }
            $this->readSstBlocks($blocks);
            break;
        }
    }

    /** @param  list<string>  $blocks */
    private function readSstBlocks(array $blocks): void
    {
        $blockIndex = 0;
        $position = 8;
        $current = $blocks[0];
        $read = function (int $n) use (&$blocks, &$blockIndex, &$current, &$position): string {
            $out = '';
            while ($n > 0) {
                if ($position >= strlen($current)) {
                    $blockIndex++;
                    if (! isset($blocks[$blockIndex])) {
                        return $out;
                    }
                    $current = $blocks[$blockIndex];
                    $position = 0;
                }
                $take = min($n, strlen($current) - $position);
                $out .= substr($current, $position, $take);
                $position += $take;
                $n -= $take;
            }

            return $out;
        };
        $unique = $this->u32($blocks[0], 4);
        for ($k = 0; $k < $unique; $k++) {
            $length = $this->u16($read(2), 0);
            $flags = ord($read(1));
            $rich = ($flags & 0x08) ? $this->u16($read(2), 0) : 0;
            $phonetic = ($flags & 0x04) ? $this->u32($read(4), 0) : 0;
            $high = $flags & 0x01;
            $string = '';
            $c = 0;
            while ($c < $length) {
                if ($position >= strlen($current)) {
                    $blockIndex++;
                    if (! isset($blocks[$blockIndex])) {
                        break;
                    }
                    $current = $blocks[$blockIndex];
                    $position = 0;
                    $high = ord($current[$position]) & 0x01;
                    $position++;
                }
                $string .= $high ? $this->utf16($read(2), 1) : $this->cp1251($read(1));
                $c++;
            }
            if ($rich) {
                $read($rich * 4);
            }
            if ($phonetic) {
                $read($phonetic);
            }
            $this->sst[] = $string;
        }
    }

    /** Pulls the Workbook/Book stream out of the OLE2 container (a big one through the FAT chain). */
    private function readWorkbookStream(string $raw): string
    {
        $sectorSize = 1 << $this->u16($raw, 0x1E);
        $firstDir = $this->u32($raw, 0x30);
        $firstDifat = $this->u32($raw, 0x44);
        $numDifat = $this->u32($raw, 0x48);

        $sector = fn (int $s): string => substr($raw, 512 + $s * $sectorSize, $sectorSize);

        $fatSectors = [];
        for ($i = 0; $i < 109; $i++) {
            $value = $this->u32($raw, 0x4C + $i * 4);
            if ($value !== 0xFFFFFFFF) {
                $fatSectors[] = $value;
            }
        }
        $next = $firstDifat;
        while ($numDifat-- > 0 && $next !== 0xFFFFFFFF && $next !== 0xFFFFFFFE) {
            $sec = $sector($next);
            $count = intval($sectorSize / 4) - 1;
            for ($i = 0; $i < $count; $i++) {
                $value = $this->u32($sec, $i * 4);
                if ($value !== 0xFFFFFFFF) {
                    $fatSectors[] = $value;
                }
            }
            $next = $this->u32($sec, $count * 4);
        }
        $fat = [];
        foreach ($fatSectors as $fatSector) {
            $sec = $sector($fatSector);
            for ($i = 0; $i < $sectorSize / 4; $i++) {
                $fat[] = $this->u32($sec, $i * 4);
            }
        }
        $chain = function (int $start) use ($sector, $fat): string {
            $out = '';
            $s = $start;
            $guard = 0;
            while ($s !== 0xFFFFFFFE && $s >= 0 && $s < count($fat) && $guard++ < 200000) {
                $out .= $sector($s);
                $s = $fat[$s];
            }

            return $out;
        };

        $directory = $chain($firstDir);
        $start = null;
        $size = 0;
        for ($offset = 0; $offset + 128 <= strlen($directory); $offset += 128) {
            $entry = substr($directory, $offset, 128);
            $nameLength = $this->u16($entry, 0x40);
            if ($nameLength <= 0) {
                continue;
            }
            $name = $this->utf16(substr($entry, 0, $nameLength - 2), (int) (($nameLength - 2) / 2));
            if ($name === 'Workbook' || $name === 'Book') {
                $start = $this->u32($entry, 0x74);
                $size = $this->u32($entry, 0x78);
            }
        }
        if ($start === null) {
            throw new PriceListException('У .xls немає потоку Workbook.');
        }

        return substr($chain($start), 0, $size);
    }

    /* ---- small helpers ---- */

    private function u16(string $s, int $o): int
    {
        return unpack('v', substr($s, $o, 2))[1];
    }

    private function u32(string $s, int $o): int
    {
        return unpack('V', substr($s, $o, 4))[1];
    }

    private function utf16(string $bytes, int $chars): string
    {
        return (string) mb_convert_encoding(substr($bytes, 0, $chars * 2), 'UTF-8', 'UTF-16LE');
    }

    private function cp1251(string $bytes): string
    {
        return (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1251');
    }

    private static function rk(int $value): float|int
    {
        $divide = $value & 1;
        $isInt = $value & 2;
        $base = $value & 0xFFFFFFFC;
        if ($isInt) {
            if ($base & 0x80000000) {
                $base -= 0x100000000;
            }
            $number = $base >> 2;
        } else {
            $number = unpack('d', "\x00\x00\x00\x00".pack('V', $base & 0xFFFFFFFF))[1];
        }

        return $divide ? $number / 100 : $number;
    }

    /** A number as a string, with no lost digits of a barcode and no machine tail. */
    private static function num(float|int $value): string
    {
        if (abs($value - round($value)) < 0.000001) {
            return number_format(round($value), 0, '.', '');
        }

        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }
}
