<?php

namespace App\Modules\Orders\Sale;

use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-447: what the storefront may sell second hand, and who is holding it.
 *
 * **What is for sale.** A variant of the `used` condition that is available and has a price above zero - the same
 * variant whose price the product page already prints as "Buy second hand" (`CatalogueProduct::usedPrice()`, ADR 0023).
 * The price is the variant's own; nothing is computed here. Several used variants of one product are offered in the
 * order the model keeps them (`sort`, `id`), so a second buyer is given the next one.
 *
 * **Who is holding it.** A used variant is ONE piece to the page. The piece is held by every sale line whose order is
 * not finished (`returned`, the legacy "С"): a finished order has handed the piece over and the manager has dealt with
 * the park, so the variant is on offer again - as it was in legacy, where all 153 sale lines sit on finished orders
 * and the same used variant was sold more than once over the years. The hold is derived from the orders, so there is
 * no flag to forget to clear. The ONE guard against two buyers is {@see self::lockAndAssertFree()}: it runs in the
 * order's transaction and takes the variant's row `FOR UPDATE` first, so two orders for one piece queue up on the
 * database, not on anybody's cart.
 *
 * The unit in the park (`fleet_units`) is not touched: the page cannot say which physical unit it sells, and taking a
 * unit out of the park is the manager's visible act (see {@see CreateOrder}).
 */
final class UsedForSale
{
    /** @return Collection<int, CatalogueProductVariant> */
    public static function variantsOf(CatalogueProduct $product): Collection
    {
        $product->loadMissing('variants');

        return $product->variants
            ->filter(fn (CatalogueProductVariant $v): bool => self::isOffered($v))
            ->values();
    }

    public static function isOffered(CatalogueProductVariant $variant): bool
    {
        return $variant->is_available && $variant->condition === VariantCondition::Used && $variant->price !== null && (float) $variant->price > 0;
    }

    /** The first used variant of the product nobody is holding, or null when there is none to sell. */
    public static function firstFree(CatalogueProduct $product): ?CatalogueProductVariant
    {
        $variants = self::variantsOf($product);
        $held = self::held($variants->pluck('id')->all());

        return $variants->first(fn (CatalogueProductVariant $v): bool => ! in_array($v->id, $held, true));
    }

    /**
     * The ids among `$variantIds` that a live sale line holds.
     *
     * @param  list<int>  $variantIds
     * @param  bool  $locking  read the latest committed rows and lock them; for the order's own transaction only
     * @return list<int>
     */
    public static function held(array $variantIds, bool $locking = false): array
    {
        if ($variantIds === []) {
            return [];
        }

        $query = DB::table('order_items as i')
            ->join('orders as o', 'o.id', '=', 'i.order_id')
            ->where('i.kind', OrderItemKind::Sale->value)
            ->where('o.status', '!=', OrderStatus::Returned->value)
            ->whereIn('i.catalogue_product_variant_id', $variantIds);

        // A locking read sees the latest committed rows; a plain one reads the transaction's snapshot, taken before this
        // request waited for the lock, and would not see the request that committed while it waited.
        return $query->when($locking, fn ($q) => $q->lockForUpdate())
            ->pluck('i.catalogue_product_variant_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Inside the order's transaction: lock the variants' rows (in id order, so two orders never wait on each other
     * crosswise), then refuse any that is not for sale or is held. What the check reads is read AFTER the lock, so a
     * request that committed while this one waited is seen.
     *
     * @param  list<int>  $variantIds
     * @return Collection<int, CatalogueProductVariant> by id, with the product
     */
    public static function lockAndAssertFree(array $variantIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $variantIds)));
        sort($ids);

        $variants = CatalogueProductVariant::query()->with('product')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($ids as $id) {
            $variant = $variants->get($id);
            if ($variant === null || ! self::isOffered($variant) || $variant->product === null) {
                throw SaleRefused::notForSale($id);
            }
        }
        foreach (self::held($ids, locking: true) as $id) {
            throw SaleRefused::taken($id);
        }

        return $variants;
    }
}
