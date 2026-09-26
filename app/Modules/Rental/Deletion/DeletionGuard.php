<?php

namespace App\Modules\Rental\Deletion;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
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
            new DeletionReason('fleet_units', 'Одиниць парку', $product->fleetUnits()->count()),
            new DeletionReason('bookings', 'Бронювань', $product->bookings()->count()),
            new DeletionReason('occupancies', 'Записів зайнятості', $product->occupancies()->count()),
        ]);
    }

    /**
     * docs/tasks/P-24-delete-guards.md, "Категорія": three different
     * relations, three different fates —
     * `catalogue_products.catalogue_category_id` (RESTRICT, the canonical
     * category — blocks), `catalogue_category_product` (CASCADE, pivot
     * rows — warns), `catalogue_categories.parent_id` (SET NULL, children —
     * warns). The keys `pivot_links`/`children` are read back by
     * `categoryBulkWarnings()` below; keep them in sync if you touch this.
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
                new DeletionReason('canonical_products', 'Товарів, для яких ця категорія канонічна', $canonicalProducts),
            ],
            warnings: [
                new DeletionReason('pivot_links', 'Звʼязків із товарами буде розірвано', $pivotLinks),
                new DeletionReason('children', 'Підкатегорій підніметься в корінь', $children),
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
                'Запасів варіантів товарів на цій локації',
                DB::table('catalogue_variant_stocks')->where('location_id', $location->id)->count(),
            ),
            new DeletionReason('fleet_units', 'Одиниць парку', $location->fleetUnits()->count()),
            new DeletionReason(
                'fleet_unit_events',
                'Подій одиниць парку',
                DB::table('fleet_unit_events')->where('location_id', $location->id)->count(),
            ),
            new DeletionReason('occupancies', 'Записів зайнятості', $location->occupancies()->count()),
            new DeletionReason('pickup_bookings', 'Бронювань із видачею тут', $location->pickupBookings()->count()),
            new DeletionReason('return_bookings', 'Бронювань із поверненням сюди', $location->returnBookings()->count()),
            new DeletionReason(
                'booking_events',
                'Подій бронювань на цій локації',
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
     * docs/tasks/P-24-delete-guards.md: the bulk-delete confirmation's
     * aggregate warning for categories — summed only over the categories
     * in `$categories` that are not themselves blocked, since a blocked
     * category's children and pivot rows are not going anywhere.
     *
     * @param  EloquentCollection<int, CatalogueCategory>  $categories
     */
    public static function categoryBulkWarnings(EloquentCollection $categories): CategoryBulkWarnings
    {
        $blocked = 0;
        $pivotLinks = 0;
        $children = 0;

        foreach ($categories as $category) {
            $check = self::forCategory($category);

            if ($check->isBlocked()) {
                $blocked++;

                continue;
            }

            $pivotLinks += $check->warning('pivot_links');
            $children += $check->warning('children');
        }

        return new CategoryBulkWarnings($blocked, $pivotLinks, $children);
    }
}
