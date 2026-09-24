<?php

namespace App\Modules\Rental\Catalogue;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Support\Facades\DB;

/**
 * P-09: the two mass actions on the catalogue screen — "Додати в категорію"
 * and "Прибрати з цієї категорії". Kept out of the Filament page for the
 * same reason as `CategoryTree`: plain data in, plain data out, testable
 * without booting Livewire.
 *
 * Both methods work through `attach()`/`detach()` on the pivot, not through
 * saving a `CatalogueProduct`. That is deliberate and it is also the trap the
 * card calls out: `CatalogueProduct::booted()`'s ADR 0016 invariant hangs on
 * `static::saving`, an event pivot operations never fire. `remove()` is the
 * one and only guard — it refuses to detach a product's canonical category —
 * there is no second line of defence in the model. Do not "simplify" this
 * by calling `sync()` on the whole set; that would delete-then-reinsert
 * every row, including the canonical one, with no saving event to catch it.
 */
final class CategoryMembership
{
    /**
     * "Товар, який уже в цій категорії, пропускається без помилки" — no
     * exception, no duplicate row (the pivot's unique(product, category)
     * would reject one anyway, but this never reaches the database).
     *
     * New rows get `sort` starting one past the category's current maximum,
     * strictly increasing within the batch, so every newly added product
     * lands at the end and in the order it was passed in — never at the
     * front, which a bare `sort = 0` default would have done.
     *
     * Does not touch `catalogue_category_id` on any product — adding a link
     * can never make the ADR 0016 invariant false, so there is nothing to
     * police here.
     *
     * @param  iterable<int>  $productIds
     */
    public static function add(CatalogueCategory $category, iterable $productIds): AddToCategoryResult
    {
        $productIds = collect($productIds)
            ->map(fn (int|string $id): int => (int) $id)
            ->unique()
            ->values();

        $existingIds = DB::table('catalogue_category_product')
            ->where('catalogue_category_id', $category->id)
            ->whereIn('catalogue_product_id', $productIds)
            ->pluck('catalogue_product_id')
            ->all();

        $maxSort = DB::table('catalogue_category_product')
            ->where('catalogue_category_id', $category->id)
            ->max('sort');

        $nextSort = ($maxSort === null ? -1 : (int) $maxSort) + 1;

        $added = 0;
        $alreadyPresent = 0;

        foreach ($productIds as $productId) {
            if (in_array($productId, $existingIds, true)) {
                $alreadyPresent++;

                continue;
            }

            $category->products()->attach($productId, ['sort' => $nextSort]);
            $nextSort++;
            $added++;
        }

        return new AddToCategoryResult($added, $alreadyPresent);
    }

    /**
     * "Для товару, якому ця категорія канонічна, зв'язок не прибирається" —
     * checked against `catalogue_category_id` on the model already in hand, no
     * extra query. Everything else is detached and counted.
     *
     * A product that simply has no pivot row for this category (reachable
     * when the list was widened by "включно з підкатегоріями" and a
     * selected row actually belongs to a descendant category, not this one)
     * is neither removed nor skipped — `detach()` reports zero affected
     * rows, and it is counted in the third bucket, `$notBelonging`
     * (docs/tasks/P-11-catalogue-polish.md item 3; previously uncounted —
     * see the P-09 port report for how this was first found).
     *
     * @param  iterable<CatalogueProduct>  $products
     */
    public static function remove(CatalogueCategory $category, iterable $products): RemoveFromCategoryResult
    {
        $removed = 0;
        $skipped = [];
        $notBelonging = [];

        foreach ($products as $product) {
            if ($product->catalogue_category_id === $category->id) {
                $skipped[] = $product;

                continue;
            }

            $affected = $category->products()->detach($product->id);

            if ($affected > 0) {
                $removed++;
            } else {
                $notBelonging[] = $product;
            }
        }

        return new RemoveFromCategoryResult($removed, $skipped, $notBelonging);
    }
}
