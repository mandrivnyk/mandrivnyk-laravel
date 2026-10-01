<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Database\Query\Builder;

/**
 * P-46 (owner decision 2026-10-01): a legacy product that is neither rented
 * (`shop_prokat.enabled = 0`) nor published (`shop_product.status = 0`) is
 * unreachable on the rental site and is not imported. A product that is only
 * sold (enabled = 0, status = 1 — the gas canisters) stays.
 *
 * This is the single definition of that rule. Every legacy query that is
 * scoped to "the rental products" applies it, so the product list, the
 * categories links, variants, images and stock rows can never disagree on
 * which products exist (a disagreement would surface as a reconciliation
 * mismatch, or as variants for a product that was never imported).
 *
 * Both columns are NOT NULL tinyint(1) (measured 2026-10-01), so the numeric
 * comparison is a number-to-number one.
 */
final class LegacyRentalScope
{
    /**
     * @param  string  $prokatAlias  alias of an already joined `shop_prokat`
     * @param  string|null  $productAlias  alias of an already joined `shop_product`;
     *                                     null joins it here as `scope_sp`
     */
    public static function apply(Builder $query, string $prokatAlias = 'sk', ?string $productAlias = null): Builder
    {
        if ($productAlias === null) {
            $productAlias = 'scope_sp';
            $query->join("shop_product as {$productAlias}", "{$productAlias}.id", '=', "{$prokatAlias}.product_id");
        }

        return $query->whereRaw("({$prokatAlias}.enabled <> 0 OR {$productAlias}.status <> 0)");
    }
}
