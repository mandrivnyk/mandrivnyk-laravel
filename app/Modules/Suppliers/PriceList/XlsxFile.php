<?php

namespace App\Modules\Suppliers\PriceList;

use XMLReader;
use ZipArchive;

/**
 * P-486: the .xlsx reader, carried over from `shopStocksyncXlsx` (372 lines, three of them Webasyst's -
 * the exceptions). It is OUR code, not a library, so ADR 0019 and ADR 0033 are untouched: no composer
 * package reads a spreadsheet here, and `composer.lock` does not move.
 *
 * It returns a sheet's rows as arrays of strings where the cell's index IS the column number
 * (A = 0, B = 1 …) and the gaps are filled with '' - that is what lets a supplier profile name a fixed
 * column and get that column. Empty rows inside the sheet exist too, so the row numbering matches Excel's.
 */
class XlsxFile implements Sheet
{
    private ZipArchive|ZipFile $zip;

    private bool $native;

    /** @var list<string>|null */
    private ?array $sharedStrings = null;

    /** @var list<array{name: string, target: string}>|null */
    private ?array $sheets = null;

    public function __construct(private readonly string $path)
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new PriceListException('Файл не знайдено або немає прав на читання: '.$path);
        }
        $this->native = class_exists('ZipArchive');
        if ($this->native) {
            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                throw new PriceListException('Не вдалося відкрити .xlsx: '.basename($path));
            }
            $this->zip = $zip;
        } else {
            $this->zip = new ZipFile($path);
        }
    }

    /** The reader may be told to work without `ext/zip` even where it exists: that is how the fallback is tested. */
    public static function withoutZipExtension(string $path): self
    {
        $file = new self($path);
        if ($file->native) {
            $file->zip->close();
        }
        $file->native = false;
        $file->zip = new ZipFile($path);
        $file->sheets = null;
        $file->sharedStrings = null;

        return $file;
    }

    public function __destruct()
    {
        if ($this->native && $this->zip instanceof ZipArchive) {
            @$this->zip->close();
        }
    }

    public function sheetNames(): array
    {
        $this->readWorkbook();

        return array_map(fn (array $sheet): string => $sheet['name'], $this->sheets);
    }

    public function readSheet(int $index = 0, int $maxRows = 0): array
    {
        $this->readWorkbook();
        if (! isset($this->sheets[$index])) {
            throw new PriceListException('В файлі немає аркуша №'.($index + 1).'.');
        }
        $xml = $this->readEntry($this->sheets[$index]['target']);
        if ($xml === false) {
            throw new PriceListException('Аркуш «'.$this->sheets[$index]['name'].'» не читається.');
        }

        $rows = [];
        $reader = new XMLReader;
        $reader->XML($xml);

        $row = [];
        $rowNumber = 0;
        $cellIndex = 0;
        $cellType = '';
        $value = '';
        $inValue = false;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                switch ($reader->name) {
                    case 'row':
                        $row = [];
                        $rowNumber = (int) $reader->getAttribute('r');
                        break;
                    case 'c':
                        $reference = (string) $reader->getAttribute('r');
                        $cellIndex = $reference === '' ? count($row) : self::columnToIndex($reference);
                        $cellType = (string) $reader->getAttribute('t');
                        $value = '';
                        break;
                    case 'v':
                    case 't':
                        $inValue = ! $reader->isEmptyElement;
                        break;
                }
            } elseif ($inValue
                && ($reader->nodeType === XMLReader::TEXT
                    || $reader->nodeType === XMLReader::CDATA
                    || $reader->nodeType === XMLReader::SIGNIFICANT_WHITESPACE)
            ) {
                $value .= $reader->value;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->name === 'v' || $reader->name === 't') {
                    $inValue = false;
                } elseif ($reader->name === 'c') {
                    $row[$cellIndex] = $this->castCell($value, $cellType);
                } elseif ($reader->name === 'row') {
                    $rows[$rowNumber > 0 ? $rowNumber - 1 : count($rows)] = self::fillGaps($row);
                    if ($maxRows > 0 && count($rows) >= $maxRows) {
                        break;
                    }
                }
            }
        }
        $reader->close();

        if ($rows === []) {
            return [];
        }
        // The empty rows inside the sheet must exist as well, so the numbering matches Excel's.
        $last = max(array_keys($rows));
        $result = [];
        for ($i = 0; $i <= $last; $i++) {
            $result[$i] = $rows[$i] ?? [];
        }

        return $result;
    }

    /** «C» -> 2, «AB12» -> 27 */
    public static function columnToIndex(string $reference): int
    {
        $index = 0;
        $length = strlen($reference);
        for ($i = 0; $i < $length; $i++) {
            $char = strtoupper($reference[$i]);
            if ($char < 'A' || $char > 'Z') {
                break;
            }
            $index = $index * 26 + (ord($char) - 64);
        }

        return $index > 0 ? $index - 1 : 0;
    }

    /**
     * Takes both spellings of a column, because suppliers send both: 3, '3' and 'D' are all index 3.
     * Null when the profile names no column at all.
     */
    public static function normalizeColumn(mixed $column): ?int
    {
        if ($column === null || $column === '' || $column === false) {
            return null;
        }
        if (is_int($column) || ctype_digit((string) $column)) {
            return max(0, (int) $column);
        }
        $column = trim((string) $column);
        if ($column === '') {
            return null;
        }

        return self::columnToIndex($column);
    }

    /**
     * @param  array<int, string>  $row
     * @return array<int, string>
     */
    private static function fillGaps(array $row): array
    {
        if ($row === []) {
            return [];
        }
        $last = max(array_keys($row));
        $filled = [];
        for ($i = 0; $i <= $last; $i++) {
            $filled[$i] = $row[$i] ?? '';
        }

        return $filled;
    }

    private function castCell(string $value, string $type): string
    {
        if ($type === 's') {
            $this->readSharedStrings();
            $id = (int) $value;

            return $this->sharedStrings[$id] ?? '';
        }
        if ($type === 'b') {
            return $value === '1' ? '1' : '0';
        }
        if ($type === 'e') {
            return '';
        }
        if ($type === '' || $type === 'n') {
            return self::normalizeNumber($value);
        }

        return trim($value);
    }

    /**
     * Excel stores numbers as 4.743131038288E12 or 1234.0000000001; a barcode and a price need the plain
     * form. The legacy's own words: the analogue of Java's String.format("%.0f").
     */
    public static function normalizeNumber(string $value): string
    {
        $value = trim($value);
        if ($value === '' || ! is_numeric($value)) {
            return $value;
        }
        $number = (float) $value;
        if (abs($number - round($number)) < 0.000001) {
            return number_format(round($number), 0, '.', '');
        }

        return rtrim(rtrim(number_format($number, 6, '.', ''), '0'), '.');
    }

    private function readWorkbook(): void
    {
        if ($this->sheets !== null) {
            return;
        }
        $workbook = $this->readEntry('xl/workbook.xml');
        if ($workbook === false) {
            throw new PriceListException('Файл не схожий на .xlsx: немає xl/workbook.xml.');
        }

        $relations = [];
        $rels = $this->readEntry('xl/_rels/workbook.xml.rels');
        if ($rels !== false && preg_match_all('~<Relationship\b[^>]*>~', $rels, $matches)) {
            foreach ($matches[0] as $tag) {
                if (preg_match('~\bId="([^"]+)"~', $tag, $id) && preg_match('~\bTarget="([^"]+)"~', $tag, $target)) {
                    $path = $target[1];
                    $path = ! str_starts_with($path, '/') ? 'xl/'.ltrim($path, './') : ltrim($path, '/');
                    $relations[$id[1]] = $path;
                }
            }
        }

        $sheets = [];
        if (preg_match_all('~<sheet\b[^>]*>~', $workbook, $matches)) {
            foreach ($matches[0] as $position => $tag) {
                $name = preg_match('~\bname="([^"]*)"~', $tag, $found)
                    ? html_entity_decode($found[1], ENT_QUOTES, 'UTF-8')
                    : 'Sheet'.($position + 1);
                $target = '';
                if (preg_match('~\br:id="([^"]+)"~', $tag, $found) && isset($relations[$found[1]])) {
                    $target = $relations[$found[1]];
                }
                if ($target === '' || ! $this->hasEntry($target)) {
                    $target = 'xl/worksheets/sheet'.($position + 1).'.xml';
                }
                $sheets[] = ['name' => $name, 'target' => $target];
            }
        }
        if ($sheets === []) {
            $sheets[] = ['name' => 'Sheet1', 'target' => 'xl/worksheets/sheet1.xml'];
        }
        $this->sheets = $sheets;
    }

    private function readSharedStrings(): void
    {
        if ($this->sharedStrings !== null) {
            return;
        }
        $this->sharedStrings = [];
        $xml = $this->readEntry('xl/sharedStrings.xml');
        if ($xml === false) {
            return;
        }
        $reader = new XMLReader;
        $reader->XML($xml);
        $current = null;
        $inText = false;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->name === 'si') {
                    $current = '';
                } elseif ($reader->name === 't' && $current !== null) {
                    $inText = ! $reader->isEmptyElement;
                }
            } elseif ($inText
                && ($reader->nodeType === XMLReader::TEXT
                    || $reader->nodeType === XMLReader::CDATA
                    || $reader->nodeType === XMLReader::SIGNIFICANT_WHITESPACE)
            ) {
                $current .= $reader->value;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->name === 't') {
                    $inText = false;
                } elseif ($reader->name === 'si') {
                    $this->sharedStrings[] = $current ?? '';
                    $current = null;
                }
            }
        }
        $reader->close();
    }

    private function readEntry(string $name): string|false
    {
        if ($this->native && $this->zip instanceof ZipArchive) {
            return $this->zip->getFromName($name);
        }

        return $this->zip->read($name);
    }

    private function hasEntry(string $name): bool
    {
        if ($this->native && $this->zip instanceof ZipArchive) {
            return $this->zip->locateName($name) !== false;
        }

        return $this->zip->has($name);
    }
}
