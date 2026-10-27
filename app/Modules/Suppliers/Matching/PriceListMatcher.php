<?php

namespace App\Modules\Suppliers\Matching;

use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\PriceList\PriceRows;

/**
 * P-488: walks the price list's items (P-486) past the catalogue index and says what became of each
 * one. It decides and WRITES NOTHING: the catalogue is P-490's, the report is P-489's.
 *
 * Every row keeps its own verdict and its own place in the file, so «немає в каталозі» can be printed
 * row by row rather than as one number - the card asks for exactly that, because unmatched is the
 * expected state here, not the exception.
 */
class PriceListMatcher
{
    /**
     * @param  list<array<string, mixed>>  $items  as {@see PriceRows} gives them
     * @return list<array<string, mixed>> the item's own fields plus: status, variant_id, product_id, candidates, used
     */
    public static function of(array $items, VariantIndex $index): array
    {
        $rows = [];
        foreach ($items as $item) {
            $result = $index->match((string) $item['match_key']);
            // The item travels on WHOLE - the supplier's own barcode, article, brand, colour and size
            // are what a report shows a person (P-489), so the verdict is added to the row, not
            // substituted for it.
            $rows[] = array_merge($item, [
                'row_number' => (int) $item['row_number'],
                'match_key' => (string) $item['match_key'],
                'key' => (string) ($item['key'] ?? ''),
                'name' => (string) ($item['name'] ?? ''),
                'price' => (float) ($item['price'] ?? 0),
                'quantity' => (int) ($item['quantity'] ?? 0),
                'status' => $result->status->value,
                'variant_id' => $result->variantId,
                'product_id' => $result->productId,
                'candidates' => $result->candidates,
                'candidate_variants' => $result->variants,
                // The used variants of the matched product: their price is derived, their stock is never touched.
                'used' => $result->productId === null
                    ? []
                    : array_map(fn (array $variant): int => $variant['id'], $index->usedOf($result->productId)),
            ]);
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows  the result of {@see self::of()}
     * @return array{rows: int, matched: int, unmatched: int, ambiguous: int, keys_in_catalogue: int}
     */
    public static function summary(array $rows, VariantIndex $index): array
    {
        $count = fn (StockSyncItemStatus $status): int => count(array_filter($rows, fn (array $row): bool => $row['status'] === $status->value));

        return [
            'rows' => count($rows),
            'matched' => $count(StockSyncItemStatus::Matched),
            'unmatched' => $count(StockSyncItemStatus::Unmatched),
            'ambiguous' => $count(StockSyncItemStatus::Ambiguous),
            'keys_in_catalogue' => $index->size(),
        ];
    }
}
