<?php

namespace App\Modules\Orders\Sale;

use App\Modules\Orders\Actions\OrderLineParser;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-483: what the storefront may sell NEW. The sibling of {@see UsedForSale}, and deliberately not merged with it: a
 * used variant is ONE piece (held or free), a new one is a QUANTITY.
 *
 * **Is there an offer.** A `new` variant that is available, has a price above zero and a stock above zero. `stock` is
 * the count imported from legacy (`shop_product_skus.count`); NULL means "not counted" - the used pieces - and is never
 * an offer of a new one. The number is a GATE here, not a figure for a page: 84 of the 107 positive stocks of new
 * variants on published products are exactly 100, the supplier's placeholder, so the page must not print it.
 *
 * **What is left is DERIVED, never decremented.** `stock` is an imported number and the next import rewrites it, so a
 * subtraction stored in it would vanish. What is left is `stock` minus the `quantity` of every sale line of a variant
 * whose order is not finished (`returned`) - read from the orders, exactly as {@see UsedForSale::held()} reads them for
 * a used piece, so there is no counter to forget to restore. The ONE guard against two buyers taking the last one is
 * {@see self::lockAndTake()}: in the order's transaction it locks the variants' rows `FOR UPDATE` first and reads what
 * is sold AFTER the lock, so a request that committed while this one waited is seen.
 */
final class NewForSale
{
    /** The date of the newest order in the legacy snapshot the stock was taken from (card P-483, measured 2026-10-26): the stock is that old. */
    public const STOCK_AS_OF = '2026-09-19';

    public static function isOffered(CatalogueProductVariant $variant): bool
    {
        return $variant->is_available
            && $variant->condition === VariantCondition::New
            && $variant->price !== null && (float) $variant->price > 0
            && $variant->stock !== null && $variant->stock > 0;
    }

    /**
     * The one place the 26.10 rule lives: a new variant that costs LESS than the used one of the same product is not
     * offered. Measured on dev 2026-10-26: on 10 published products the new is cheaper than the used (down to -89 %),
     * and 6 of them have a stock above zero, so the button would stand on them by itself; the owner will correct those
     * prices by hand after legacy is switched off, and "selling silently at a senseless price" is not allowed (P-483).
     * Not offered, not corrected: no price is changed here. WHEN THE PRICES ARE FIXED, make this return true.
     * The used price is the one the page prints (ADR 0023, `CatalogueProduct::usedPrice`); a product with no priced
     * used variant has nothing to compare with and is not held back.
     */
    public static function priceIsSane(CatalogueProductVariant $variant, CatalogueProduct $product): bool
    {
        $product->loadMissing('variants');
        $used = $product->usedPrice;

        return $used === null || (float) $used <= 0 || (float) $variant->price >= (float) $used;
    }

    /**
     * The new variants of a product the page may offer: on offer, with something left, and with a sane price
     * ({@see self::priceIsSane()}), in the order the model keeps them (`sort`, `id`) as {@see UsedForSale::variantsOf()}
     * does. ONE query reads what is sold, for all of them. No number of units leaves this method: stock is a gate.
     *
     * @return Collection<int, CatalogueProductVariant>
     */
    public static function offersOf(CatalogueProduct $product): Collection
    {
        $product->loadMissing('variants');

        $candidates = $product->variants
            ->filter(fn (CatalogueProductVariant $v): bool => self::isOffered($v) && self::priceIsSane($v, $product))
            ->values();
        $sold = self::soldOf($candidates->pluck('id')->map(fn ($id) => (int) $id)->all());

        $offers = $candidates
            ->filter(fn (CatalogueProductVariant $v): bool => (int) $v->stock - ($sold[(int) $v->id] ?? 0) > 0)
            ->values();
        // The names are read for the whole offer at once, not one variant at a time.
        $offers->loadMissing('translations');

        return $offers;
    }

    /** The variant's name in the language, else in the other one, else its article; null when it has none of them. */
    public static function variantName(CatalogueProductVariant $variant, string $locale): ?string
    {
        $variant->loadMissing('translations');
        $names = $variant->translations->pluck('name', 'locale');
        foreach ([$locale, 'uk', 'ru'] as $try) {
            if (filled($names->get($try))) {
                return trim((string) $names->get($try));
            }
        }

        return filled($variant->article) ? trim((string) $variant->article) : null;
    }

    /** What a cart line and an order line call a new thing: the product, the mark "new" and the variant's name. */
    public static function lineName(CatalogueProductVariant $variant, string $locale): string
    {
        $name = OrderLineParser::itemNameSnapshot($variant->product, $locale);
        $mark = trans('sites.cart.new_mark', [], $locale);
        $variantName = self::variantName($variant, $locale);

        return $name.' ('.$mark.($variantName === null ? '' : ': '.$variantName).')';
    }

    /**
     * Units on live sale lines (order not `returned`), per variant id; a variant nobody bought is absent.
     *
     * @param  list<int>  $variantIds
     * @param  bool  $locking  read the latest committed rows and lock them; for the order's own transaction only
     * @return array<int, int>
     */
    public static function soldOf(array $variantIds, bool $locking = false): array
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
        $rows = $query->when($locking, fn ($q) => $q->lockForUpdate())
            ->get(['i.catalogue_product_variant_id as variant_id', 'i.quantity as quantity']);

        $sold = [];
        foreach ($rows as $row) {
            $sold[(int) $row->variant_id] = ($sold[(int) $row->variant_id] ?? 0) + (int) ceil((float) $row->quantity);
        }

        return $sold;
    }

    /** What is left of a variant's stock after the live sale lines, never below zero. */
    public static function availableOf(CatalogueProductVariant $variant): int
    {
        if ($variant->stock === null) {
            return 0;
        }

        return max(0, (int) $variant->stock - (self::soldOf([(int) $variant->id])[(int) $variant->id] ?? 0));
    }

    /**
     * Inside the order's transaction: lock the variants' rows (in id order, so two orders never wait on each other
     * crosswise), then refuse any that is not for sale or has too little left. What the check reads is read AFTER
     * the lock.
     *
     * P-614: how many are asked for is now said, because a visitor may want three of a new thing. A variant not
     * named in `$wanted` is one unit, which is every caller written before that card.
     *
     * @param  list<int>  $variantIds
     * @param  array<int, int>  $wanted  variant id => units asked for
     * @return Collection<int, CatalogueProductVariant> by id, with the product
     */
    public static function lockAndTake(array $variantIds, array $wanted = []): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $variantIds)));
        sort($ids);

        $variants = CatalogueProductVariant::query()->with('product')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($ids as $id) {
            $variant = $variants->get($id);
            if ($variant === null || ! self::isOffered($variant) || $variant->product === null || ! self::priceIsSane($variant, $variant->product)) {
                throw SaleRefused::notNewForSale($id);
            }
        }

        $sold = self::soldOf($ids, locking: true);
        foreach ($ids as $id) {
            if ((int) $variants->get($id)->stock - ($sold[$id] ?? 0) < max(1, (int) ($wanted[$id] ?? 1))) {
                throw SaleRefused::soldOut($id);
            }
        }

        return $variants;
    }
}
