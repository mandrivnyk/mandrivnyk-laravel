<?php

namespace App\Modules\Suppliers\Matching;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Suppliers\Enums\StockSyncMatchTarget;
use App\Modules\Suppliers\PriceList\MatchKey;
use Illuminate\Support\Facades\DB;

/**
 * P-488: the index a price list is matched against, carried over from `shopStocksyncMatcher` (174
 * lines). TWO axes, and mixing them is the one mistake that costs someone else's catalogue:
 *
 * ```
 * what is read in the PRICE LIST   barcode | vendor_code     - ColumnMap::keyColumn(), P-486
 * what it is compared WITH HERE    scanbarcode -> our barcode | sku -> our article
 * ```
 *
 * Both are the supplier profile's, and one supplier has ONE pair. A supplier's article is never
 * compared with our barcode just because the two look alike.
 *
 * USED VARIANTS take no part in the matching. They are found BY PRODUCT, exactly as in the legacy -
 * but where the legacy had to recognise them by the words «б/в», «б/у», «used» in a name, our schema
 * says it outright: `condition = used` (P-338).
 *
 * The barcode cell may hold SEVERAL values (it was a multi-line field in the old database), so it is
 * split on newlines, commas and semicolons - the legacy's `splitKeys()`.
 */
class VariantIndex
{
    /** @var array<string, list<array{id: int, product_id: int, article: ?string, barcode: ?string, price: ?string}>>|null */
    private ?array $index = null;

    /** @var array<int, list<array{id: int, product_id: int, price: ?string}>>|null */
    private ?array $used = null;

    /** @var array<int, list<string>>|null */
    private ?array $keys = null;

    public function __construct(public readonly StockSyncMatchTarget $target = StockSyncMatchTarget::ScanBarcode) {}

    /** How many keys of new variants the catalogue gives - the number that says what a price list can reach. */
    public function size(): int
    {
        $this->build();

        return count($this->index);
    }

    public function match(string $matchKey): MatchResult
    {
        $this->build();
        if ($matchKey === '' || ! isset($this->index[$matchKey])) {
            return new MatchResult(MatchStatus::of(0));
        }
        $found = $this->index[$matchKey];
        if (count($found) > 1) {
            return new MatchResult(
                MatchStatus::of(count($found)),
                candidates: count($found),
                variants: array_map(fn (array $variant): array => ['id' => $variant['id'], 'product_id' => $variant['product_id']], $found),
            );
        }

        return new MatchResult(
            MatchStatus::of(1),
            variantId: $found[0]['id'],
            productId: $found[0]['product_id'],
            candidates: 1,
        );
    }

    /**
     * P-525: the normalised keys a new variant carries, in the order of its cell. The legacy's shared plan
     * gives a variant the FIRST of its keys that is ambiguous in the file, so the order is part of the rule.
     *
     * @return list<string>
     */
    public function keysOf(int $variantId): array
    {
        $this->build();

        return $this->keys[$variantId] ?? [];
    }

    /** The used variants of the same product as a matched new one. */
    public function usedOf(int $productId): array
    {
        $this->build();

        return $this->used[$productId] ?? [];
    }

    /** After an import the catalogue has changed, so the index has to be built again. */
    public function reset(): void
    {
        $this->index = null;
        $this->used = null;
        $this->keys = null;
    }

    /** The column of OUR side: the profile's second axis, and nothing else decides it. */
    public function column(): string
    {
        return $this->target === StockSyncMatchTarget::ScanBarcode ? 'barcode' : 'article';
    }

    private function build(): void
    {
        if ($this->index !== null) {
            return;
        }
        $this->index = [];
        $this->used = [];
        $this->keys = [];
        $column = $this->column();

        $rows = DB::table('catalogue_product_variants')
            ->select(['id', 'catalogue_product_id', 'condition', 'article', 'barcode', 'price'])
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $variant = [
                'id' => (int) $row->id,
                'product_id' => (int) $row->catalogue_product_id,
                'article' => $row->article,
                'barcode' => $row->barcode,
                'price' => $row->price,
            ];
            if ($row->condition === VariantCondition::Used->value) {
                $this->used[$variant['product_id']][] = $variant;

                continue;
            }
            foreach (self::splitKeys((string) ($column === 'barcode' ? $row->barcode : $row->article)) as $raw) {
                $key = MatchKey::normalize($raw);
                if ($key === '') {
                    continue;
                }
                if (! in_array($key, $this->keys[$variant['id']] ?? [], true)) {
                    $this->keys[$variant['id']][] = $key;
                }
                // The same variant is never added twice under the same key.
                if (! isset($this->index[$key]) || end($this->index[$key])['id'] !== $variant['id']) {
                    $this->index[$key][] = $variant;
                }
            }
        }
    }

    /** @return list<string> */
    public static function splitKeys(string $value): array
    {
        $parts = preg_split('~[\r\n,;]+~', $value);

        return $parts === false ? [$value] : array_values($parts);
    }
}
