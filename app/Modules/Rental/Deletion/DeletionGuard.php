<?php

namespace App\Modules\Rental\Deletion;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-24-delete-guards.md: "Три сутності, три різні відповіді" —
 * one small class describing all three, because the *shape* of the answer
 * (named reasons with counts, blocking or not) is identical even though the
 * relations behind it are not. docs/tasks/P-23-delete-product.md fixed the
 * schema; this class is what turns those FK rules into a sentence instead
 * of a 500, and the three `for*()` methods below are deliberately the only
 * place that lists which relation belongs to which entity — a Filament
 * resource never queries a RESTRICT relation directly.
 *
 * No dependency on Filament, same as `App\Modules\Rental\Catalogue\*` —
 * resources only turn a `DeletionCheck`/`BulkDeletionResult` into a
 * `Notification`, they do not compute one.
 */
final class DeletionGuard
{
    /**
     * docs/tasks/P-24-delete-guards.md, "Товар": `fleet_units`,
     * `occupancies` and `rental_bookings` are the three RESTRICT relations
     * `P-23` left in place on purpose (the fourth, `rental_tariffs`, was
     * turned into CASCADE by that card — it is part of the product, not
     * its operational history, so it is not a blocker here at all).
     */
    public static function forProduct(CatalogueProduct $product): DeletionCheck
    {
        return new DeletionCheck(blockers: [
            new DeletionReason('fleet_units', __('Одиниць парку'), $product->fleetUnits()->count()),
            new DeletionReason('bookings', __('Бронювань'), $product->bookings()->count()),
            new DeletionReason('occupancies', __('Записів зайнятості'), $product->occupancies()->count()),
        ]);
    }

    /**
     * docs/tasks/P-64-create-variant.md: `order_items.catalogue_product_variant_id`
     * is RESTRICT — an order line that names this variant keeps it. Every
     * other relation of a variant (translations, supplier stocks, stocks,
     * image picks, attribute values) cascades, and `main_variant_id` is
     * SET NULL; none of them blocks.
     */
    public static function forVariant(CatalogueProductVariant $variant): DeletionCheck
    {
        return new DeletionCheck(blockers: [
            new DeletionReason(
                'order_items',
                __('Позицій у замовленнях'),
                DB::table('order_items')->where('catalogue_product_variant_id', $variant->id)->count(),
            ),
        ]);
    }

    /**
     * docs/tasks/P-24-delete-guards.md, "Категорія", updated by
     * docs/tasks/P-27-category-children.md: two different fates now, not
     * three — `catalogue_products.catalogue_category_id` (RESTRICT, the
     * canonical category) and, since P-27,
     * `catalogue_categories.parent_id` (RESTRICT, children) both **block**;
     * `catalogue_category_product` (CASCADE, pivot rows) still only
     * **warns** — it is a different kind of relation, and P-27 only moved
     * the parent/child one. The key `pivot_links` is read back by
     * `categoryBulkWarnings()` below; keep it in sync if you touch this.
     */
    public static function forCategory(CatalogueCategory $category): DeletionCheck
    {
        $canonicalProducts = CatalogueProduct::query()
            ->where('catalogue_category_id', $category->id)
            ->count();

        $pivotLinks = DB::table('catalogue_category_product')
            ->where('catalogue_category_id', $category->id)
            ->count();

        $children = $category->children()->count();

        return new DeletionCheck(
            blockers: [
                new DeletionReason('canonical_products', __('Товарів, для яких ця категорія канонічна'), $canonicalProducts),
                new DeletionReason('children', __('Підкатегорій усередині'), $children),
            ],
            warnings: [
                new DeletionReason('pivot_links', __('Звʼязків із товарами буде розірвано'), $pivotLinks),
            ],
        );
    }

    /**
     * docs/tasks/P-24-delete-guards.md, "Локація": all seven RESTRICT
     * relations named in the card. None of them are on the `Location`
     * model as a relation for the three not already used elsewhere
     * (`catalogue_variant_stocks`, `fleet_unit_events`,
     * `rental_booking_events`) — queried directly rather than adding
     * relations to the model only this class would use.
     */
    public static function forLocation(Location $location): DeletionCheck
    {
        return new DeletionCheck(blockers: [
            new DeletionReason(
                'variant_stocks',
                __('Запасів варіантів товарів на цій локації'),
                DB::table('catalogue_variant_stocks')->where('location_id', $location->id)->count(),
            ),
            new DeletionReason('fleet_units', __('Одиниць парку'), $location->fleetUnits()->count()),
            new DeletionReason(
                'fleet_unit_events',
                __('Подій одиниць парку'),
                DB::table('fleet_unit_events')->where('location_id', $location->id)->count(),
            ),
            new DeletionReason('occupancies', __('Записів зайнятості'), $location->occupancies()->count()),
            new DeletionReason('pickup_bookings', __('Бронювань із видачею тут'), $location->pickupBookings()->count()),
            new DeletionReason('return_bookings', __('Бронювань із поверненням сюди'), $location->returnBookings()->count()),
            new DeletionReason(
                'booking_events',
                __('Подій бронювань на цій локації'),
                DB::table('rental_booking_events')->where('location_id', $location->id)->count(),
            ),
        ]);
    }

    /**
     * docs/tasks/P-09-catalogue-bulk-actions.md's standing rule, applied to
     * deletion: deletes every record `$check` does not block, and reports
     * how many were skipped and why. `$check` is one of the `for*()`
     * methods above, passed in rather than the entity type, so this one
     * method serves the product/category/location bulk actions alike.
     *
     * @param  EloquentCollection<int, Model>  $records
     */
    public static function deleteMany(EloquentCollection $records, Closure $check): BulkDeletionResult
    {
        $deleted = 0;
        $skipped = 0;

        /** @var array<string, array{label: string, count: int}> $skippedByReason */
        $skippedByReason = [];

        foreach ($records as $record) {
            $result = $check($record);

            if ($result->isBlocked()) {
                $skipped++;

                foreach ($result->blockers as $reason) {
                    if ($reason->count <= 0) {
                        continue;
                    }

                    $skippedByReason[$reason->key] ??= ['label' => $reason->label, 'count' => 0];
                    $skippedByReason[$reason->key]['count']++;
                }

                continue;
            }

            $record->delete();
            $deleted++;
        }

        return new BulkDeletionResult($deleted, $skipped, $skippedByReason);
    }

    /**
     * docs/tasks/P-24-delete-guards.md, updated by
     * docs/tasks/P-27-category-children.md: the bulk-delete confirmation's
     * aggregate warning for categories — summed only over the categories
     * in `$categories` that are not themselves blocked, since a blocked
     * category is not going anywhere and neither are its pivot rows.
     * Children no longer have a total of their own here: since P-27 a
     * category with children is *blocked*, not warned about, so it is
     * already counted under `$blocked` like any other blocker.
     *
     * @param  EloquentCollection<int, CatalogueCategory>  $categories
     */
    public static function categoryBulkWarnings(EloquentCollection $categories): CategoryBulkWarnings
    {
        $blocked = 0;
        $pivotLinks = 0;

        foreach ($categories as $category) {
            $check = self::forCategory($category);

            if ($check->isBlocked()) {
                $blocked++;

                continue;
            }

            $pivotLinks += $check->warning('pivot_links');
        }

        return new CategoryBulkWarnings($blocked, $pivotLinks);
    }
}
