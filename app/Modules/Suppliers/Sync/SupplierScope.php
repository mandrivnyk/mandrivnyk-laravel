<?php

namespace App\Modules\Suppliers\Sync;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Matching\VariantIndex;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\MatchKey;
use Illuminate\Support\Facades\DB;

/**
 * P-489: which variants a supplier's price list is allowed to ZERO - carried over from
 * `shopStocksyncRunner::absentToZero()`, the legacy's own single source for the preview and the import
 * alike (its comment says so, and for the same reason: the two must not disagree).
 *
 * The scope is the profile's BRANDS, not «everything that did not match»: a price list that lost half
 * its rows must not empty the shelf of another supplier. The brand is our `brand` attribute (id 7 on
 * dev, 43 options, 169 products carry one - measured 27.10), compared with `LIKE %brand%` exactly as
 * the legacy compared its feature value.
 *
 * Four exclusions, all the legacy's:
 *
 * - a variant the file DID supply (it is being updated, not zeroed);
 * - a used variant (its stock is never touched; `condition = used`, P-483);
 * - a variant with an empty key (nothing to hold on to);
 * - a variant whose key is AMBIGUOUS (the same key on several variants is never zeroed blindly).
 *
 * A stock that is already exactly 0 is skipped because there is nothing to change. A NULL is not
 * skipped: in the legacy it meant «available without counting» and was zeroed, and this is a port.
 */
class SupplierScope
{
    /**
     * P-658: each record carries the ARTICLE of our variant and the NAME of its product as well. A zeroed
     * row has no line in the file, so there is nothing of the supplier's to write in the log's own
     * `vendor_code`/`name` - and those two columns stood empty, which put «—» on the screen beside a row
     * that says «обнулено» and never said WHAT. The ids were already there; the words were not.
     *
     * They are read HERE, with the scope, and not on the screen, so the log keeps a snapshot: the variant
     * may be gone by the time anyone opens the run (P-333 deletes what vanished from the source), and the
     * matched rows beside it are snapshots of the file in the same way.
     *
     * @param  list<int>  $suppliedVariantIds  variants this file matched
     * @return list<array{variant_id: int, product_id: int, vendor_code: string, name: string, stock_from: ?int, stock_to: ?int, supplier_from: ?int, supplier_changes: bool}>
     */
    public static function absentToZero(StockSyncSupplier $supplier, VariantIndex $index, array $suppliedVariantIds): array
    {
        if (! $supplier->zero_missing || ! $supplier->update_stock) {
            return [];
        }
        $brands = array_values(array_filter(array_map('trim', (array) ($supplier->brands ?? []))));
        if ($brands === []) {
            // No brands named: the legacy refuses to guess the scope, and so do we.
            return [];
        }

        $column = $index->column();
        $supplied = array_flip($suppliedVariantIds);

        $rows = DB::table('catalogue_product_variants as v')
            ->join('catalogue_attribute_values as av', 'av.catalogue_product_id', '=', 'v.catalogue_product_id')
            ->join('catalogue_attribute_value_options as o', 'o.id', '=', 'av.catalogue_attribute_value_option_id')
            ->join('catalogue_attributes as a', 'a.id', '=', 'o.catalogue_attribute_id')
            ->where('a.code', 'brand')
            ->where(function ($where) use ($brands) {
                foreach ($brands as $brand) {
                    $where->orWhere('o.value', 'like', '%'.$brand.'%');
                }
            })
            ->where('v.condition', VariantCondition::New->value)
            ->select(['v.id as variant_id', 'v.catalogue_product_id as product_id', 'v.article as article', 'v.stock as stock_from', 'v.'.$column.' as key_value'])
            ->distinct()
            ->orderBy('v.id')
            ->get();

        // P-526: zeroing is the supplier's own part going to zero - its ROW - and the total drops by that
        // amount only. A variant the supplier never wrote a row for has nothing of the supplier's to zero.
        $held = SupplierShare::rows($rows->pluck('variant_id')->map(fn ($id): int => (int) $id)->all(), SupplierShare::supplierId($supplier));

        $out = [];
        foreach ($rows as $row) {
            if (isset($supplied[(int) $row->variant_id])) {
                continue;
            }
            if ((int) $row->stock_from === 0 && $row->stock_from !== null) {
                continue;
            }
            $key = MatchKey::normalize((string) $row->key_value);
            if ($key === '') {
                continue;
            }
            if ($index->match($key)->status === StockSyncItemStatus::Ambiguous) {
                continue;
            }
            $from = $row->stock_from === null ? null : (int) $row->stock_from;
            $change = SupplierShare::change($from, $held[(int) $row->variant_id] ?? [], 0);
            // Counted only when the TOTAL moves: the run's numbers are what the database will say.
            if (! isset($change['stock'])) {
                continue;
            }
            $out[] = [
                'variant_id' => (int) $row->variant_id,
                'product_id' => (int) $row->product_id,
                'vendor_code' => (string) $row->article,
                'name' => '',
                'stock_from' => $from,
                'stock_to' => $change['stock']['to'],
                'supplier_from' => $change['supplier']['from'] ?? null,
                'supplier_changes' => isset($change['supplier']),
            ];
        }

        return self::named($out);
    }

    /**
     * The name of each product the scope zeroes, ru first and uk after it - the order every other admin
     * screen of the catalogue reads a product by (CatalogueProductResource, RentalCatalogue), because the
     * data came from the legacy in Russian and a product without a Ukrainian name is an ordinary state.
     *
     * One query for the whole plan, not one per row: a price list that lost a brand zeroes hundreds.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function named(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $names = [];
        $found = DB::table('catalogue_product_translations')
            ->whereIn('catalogue_product_id', array_values(array_unique(array_column($rows, 'product_id'))))
            ->whereIn('locale', ['ru', 'uk'])
            ->select(['catalogue_product_id', 'locale', 'name'])
            ->get();
        foreach (['uk', 'ru'] as $locale) {
            foreach ($found->where('locale', $locale) as $translation) {
                $name = trim((string) $translation->name);
                if ($name !== '') {
                    $names[(int) $translation->catalogue_product_id] = $name;
                }
            }
        }

        return array_map(fn (array $row): array => array_merge($row, ['name' => $names[$row['product_id']] ?? '']), $rows);
    }
}
