<?php

namespace App\Modules\Suppliers\PriceList;

use App\Modules\Suppliers\Enums\StockSyncQuantity;

/**
 * P-486: the sheet's rows become the price list's items, carried over from `shopStocksyncParser`. It
 * decides nothing about our catalogue: it reads the columns the profile names, normalizes the key and
 * hands back a LIST. Nothing is matched here (P-488) and nothing is written anywhere (P-490).
 *
 * Two rules of the legacy are kept word for word, and both are load-bearing:
 *
 * - a row whose price column holds something that is not a number is a HEADER or a separator, not an
 *   item - that is how a price list with titles in the middle reads correctly;
 * - rows with the same key are ONE item: the quantity adds up and the price is the last non-zero one.
 *   One article really does come in several rows (different sizes of one box, a split delivery), and
 *   taking only the first would understate the stock.
 */
class PriceRows
{
    /**
     * @param  array<int, array<int, string>>  $rows  as a {@see Sheet} returns them
     * @return list<array{row_number: int, match_key: string, key: string, barcode: string, vendor_code: string, name: string, brand: string, color: string, size: string, price: float, price_opt: float, quantity: int}>
     */
    public static function of(array $rows, PriceProfile $profile): array
    {
        $map = $profile->columns;
        $keyColumn = $map->keyColumn();
        $priceColumn = $map->column('price');
        $items = [];

        foreach ($rows as $index => $row) {
            if ($index < $profile->skipRows) {
                continue;
            }
            if (! is_array($row) || $row === []) {
                continue;
            }

            $keyValue = $keyColumn === null ? '' : self::cell($row, $keyColumn);
            $matchKey = MatchKey::normalize($keyValue);
            if ($matchKey === '') {
                continue;
            }

            $priceRaw = self::cell($row, $priceColumn);
            if ($priceColumn !== null && ! self::isNumber($priceRaw)) {
                // The legacy's words: a row without a numeric price is a header or a separator.
                continue;
            }

            $items[] = [
                'row_number' => $index + 1,
                'match_key' => $matchKey,
                // The identifier AS WRITTEN in the file, for a person to read: the match key is
                // normalized for comparison, the human sees «TRT-081».
                'key' => $keyValue,
                'barcode' => self::cell($row, $map->column('barcode')),
                'vendor_code' => self::cell($row, $map->column('vendor_code')),
                'name' => self::cell($row, $map->column('name')),
                'brand' => self::cell($row, $map->column('brand')),
                'color' => self::cell($row, $map->column('color')),
                'size' => self::cell($row, $map->column('size')),
                'price' => self::price($priceRaw, $profile),
                'price_opt' => self::number(self::cell($row, $map->column('price_opt'))),
                'quantity' => self::quantity($row, $profile),
            ];
        }

        return $items;
    }

    /**
     * Rows with one key become one item: the quantity adds up, the price is the last non-zero one.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, array<string, mixed>> match_key => item
     */
    public static function aggregate(array $items): array
    {
        $aggregated = [];
        foreach ($items as $item) {
            $key = $item['match_key'];
            if (! isset($aggregated[$key])) {
                $aggregated[$key] = $item;

                continue;
            }
            $aggregated[$key]['quantity'] += $item['quantity'];
            if ($item['price'] > 0) {
                $aggregated[$key]['price'] = $item['price'];
            }
            if ($item['price_opt'] > 0) {
                $aggregated[$key]['price_opt'] = $item['price_opt'];
            }
        }

        return $aggregated;
    }

    /** @param  array<int, string>  $row */
    private static function cell(array $row, ?int $column): string
    {
        if ($column === null || ! isset($row[$column])) {
            return '';
        }

        return trim((string) $row[$column]);
    }

    private static function isNumber(string $value): bool
    {
        return $value !== '' && is_numeric(str_replace([' ', ','], ['', '.'], $value));
    }

    private static function number(string $value): float
    {
        $value = str_replace([' ', "\xc2\xa0", ','], ['', '', '.'], $value);

        return is_numeric($value) ? (float) $value : 0.0;
    }

    private static function price(string $value, PriceProfile $profile): float
    {
        $price = self::number($value) * $profile->priceMultiplier;

        return PriceRounding::apply(
            $price,
            $profile->columns->roundMode,
            $profile->columns->roundStep,
            $profile->priceRound,
        );
    }

    /** @param  array<int, string>  $row */
    private static function quantity(array $row, PriceProfile $profile): int
    {
        $constant = $profile->defaultQuantity;
        if ($profile->columns->quantityMode === StockSyncQuantity::Constant) {
            return $constant;
        }

        $value = self::cell($row, $profile->columns->column('quantity'));
        if ($profile->columns->quantityMode === StockSyncQuantity::Flag) {
            // Tramp's price list marks availability with any character at all, not with a number.
            return $value === '' ? 0 : max(1, $constant);
        }
        if ($profile->columns->quantityMode === StockSyncQuantity::Marker) {
            // P-661: WHICH phrase, not whether there is one. «Немає в наявності» is a non-empty cell
            // that means nought, and the flag mode above cannot tell it from «В наявності».
            return in_array(ColumnMap::fold($value), $profile->columns->stockMarkers, true)
                ? max(1, $constant)
                : 0;
        }

        return max(0, (int) self::number($value));
    }
}
