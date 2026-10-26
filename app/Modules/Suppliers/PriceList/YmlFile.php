<?php

namespace App\Modules\Suppliers\PriceList;

use XMLReader;

/**
 * P-486: the YML (Yandex Market / Prom) reader, carried over from `shopStocksyncYml` (190 lines, none
 * of them Webasyst's). Each `<offer>` becomes one «row» with fixed columns, so a supplier profile maps
 * indexes the same way it does for a spreadsheet and nothing above this knows the difference.
 *
 * The columns (0-based), the legacy's own order:
 *   0 id, 1 name, 2 price, 3 vendorCode (the id when empty), 4 quantity_in_stock,
 *   5 available, 6 vendor (brand), 7 colour param, 8 size param, 9 barcode param
 *
 * Streaming XMLReader: a few MB and thousands of offers are never held in memory whole.
 */
class YmlFile implements Sheet
{
    public function __construct(private readonly string $path)
    {
        if (! is_readable($path)) {
            throw new PriceListException('Файл не знайдено або немає прав на читання: '.$path);
        }
    }

    /** YML is one sheet. */
    public function sheetNames(): array
    {
        return ['YML'];
    }

    public function readSheet(int $index = 0, int $maxRows = 0): array
    {
        $reader = new XMLReader;
        if (! @$reader->open($this->path)) {
            throw new PriceListException('Не вдалося відкрити YML: '.basename($this->path));
        }

        $rows = [];
        $current = null;  // the offer being read
        $tag = null;      // the child tag whose text is expected
        $param = null;    // the `name` attribute of a <param>

        while ($reader->read()) {
            $type = $reader->nodeType;

            if ($type === XMLReader::ELEMENT) {
                $name = $reader->localName;
                if ($name === 'offer') {
                    $current = self::blank();
                    $current['id'] = (string) $reader->getAttribute('id');
                    $current['available'] = (string) $reader->getAttribute('available');
                    $tag = null;
                    $param = null;
                    if ($reader->isEmptyElement) {
                        $rows[] = self::flatten($current);
                        $current = null;
                    }

                    continue;
                }
                if ($current !== null) {
                    $tag = $name;
                    $param = $name === 'param' ? mb_strtolower((string) $reader->getAttribute('name'), 'UTF-8') : null;
                    if ($reader->isEmptyElement) {
                        $tag = null; // <prices/>, <oldprice/>, <country/> - no text of their own
                    }
                }

                continue;
            }

            if (($type === XMLReader::TEXT || $type === XMLReader::CDATA) && $current !== null && $tag !== null) {
                $value = trim((string) $reader->value);
                if ($value !== '') {
                    self::assign($current, $tag, $param, $value);
                }

                continue;
            }

            if ($type === XMLReader::END_ELEMENT) {
                if ($reader->localName === 'offer' && $current !== null) {
                    $rows[] = self::flatten($current);
                    $current = null;
                    $tag = null;
                    $param = null;
                    if ($maxRows > 0 && count($rows) >= $maxRows) {
                        break;
                    }
                } else {
                    $tag = null; // a child closed: what follows is whitespace, not its value
                }
            }
        }
        $reader->close();

        return $rows;
    }

    /** @return array<string, string> */
    private static function blank(): array
    {
        return [
            'id' => '', 'name' => '', 'price' => '', 'vendorCode' => '', 'quantity' => '',
            'available' => '', 'vendor' => '', 'color' => '', 'size' => '', 'barcode' => '',
        ];
    }

    /** @param  array<string, string>  $current */
    private static function assign(array &$current, string $tag, ?string $param, string $value): void
    {
        switch ($tag) {
            case 'name': $current['name'] = $value;
                break;
            case 'price': $current['price'] = $value;
                break;
            case 'vendorCode': $current['vendorCode'] = $value;
                break;
            case 'quantity_in_stock': $current['quantity'] = $value;
                break;
            case 'vendor': $current['vendor'] = $value;
                break;
            case 'barcode': $current['barcode'] = $value;
                break;
            case 'param':
                if (in_array($param, ['kolr', 'color', 'цвет', 'колір'], true)) {
                    $current['color'] = $value;
                } elseif (in_array($param, ['rozmir', 'размер', 'розмір', 'size'], true)) {
                    $current['size'] = $value;
                } elseif ($param !== null && (mb_strpos($param, 'штрих') !== false
                    || in_array($param, ['ean', 'gtin', 'barcode'], true))) {
                    $current['barcode'] = $value;
                }
                break;
        }
    }

    /**
     * @param  array<string, string>  $current
     * @return array<int, string>
     */
    private static function flatten(array $current): array
    {
        return [
            $current['id'],
            $current['name'],
            $current['price'],
            $current['vendorCode'] !== '' ? $current['vendorCode'] : $current['id'],
            $current['quantity'],
            $current['available'],
            $current['vendor'],
            $current['color'],
            $current['size'],
            $current['barcode'],
        ];
    }
}
