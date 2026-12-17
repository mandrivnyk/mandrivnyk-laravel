<?php

namespace App\Modules\Rental\Filament\Support;

use App\Modules\Rental\Catalogue\CategoryMembership;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Support\Facades\DB;

/**
 * P-668: the «Категорії» field of the product form — the product's membership in the pivot
 * `catalogue_category_product`, which is what the catalogue tree and the storefront read. Until this
 * card the only way to add a product to a second category was the mass action of the catalogue screen
 * (P-09).
 *
 * Written through {@see CategoryMembership}, one `add()`/`remove()` per category that actually
 * changed, and NOT through `sync()` on the whole set. That is not a preference: `sync()` deletes and
 * re-inserts every row of the product, the canonical one included, and the ADR 0016 invariant hangs on
 * `CatalogueProduct::saving`, an event no pivot operation fires. `remove()` refuses to detach a
 * canonical category, so it is the second line of defence under the first one below.
 *
 * The canonical category is added back unconditionally, whatever the form sent: it is the product's
 * own category (`catalogue_category_id`), set by the Select above the field, and ADR 0016 says it is
 * always a member. Clearing it in this field therefore does nothing — the helper text says so.
 *
 * `categories` is not a column, so the field is not dehydrated at all: the pages read its state after
 * the row is written and apply the membership then - the same shape as the translations, which are
 * also written beside the row rather than with it.
 */
trait SyncsExtraCategories
{
    /**
     * What the field holds, read from the form's own state: the field is `dehydrated(false)`, so it
     * never travels with the row's data - and that is what keeps it out of the journal's column set
     * too (`JournalsCatalogueChanges::journalColumns()` takes the dehydrated plain fields, and a
     * relation compared as a column prints whole models as JSON).
     *
     * @return list<int>
     */
    protected function chosenCategories(): array
    {
        $categories = $this->data['categories'] ?? [];

        return collect(is_array($categories) ? $categories : [])
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /** What the field shows when the form opens: every category the product belongs to. */
    protected function categoriesForFill(CatalogueProduct $product): array
    {
        return $product->categories()->pluck('catalogue_categories.id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @param  list<int>  $chosen */
    protected function syncExtraCategories(CatalogueProduct $product, array $chosen): void
    {
        $product->refresh();
        $wanted = collect($chosen);
        if ($product->catalogue_category_id !== null) {
            $wanted = $wanted->push((int) $product->catalogue_category_id);
        }
        $wanted = $wanted->unique()->values();

        $current = collect(DB::table('catalogue_category_product')
            ->where('catalogue_product_id', $product->id)
            ->pluck('catalogue_category_id')
            ->map(fn ($id): int => (int) $id));

        foreach ($wanted->diff($current) as $id) {
            $category = CatalogueCategory::find($id);
            if ($category !== null) {
                CategoryMembership::add($category, [$product->id]);
            }
        }

        foreach ($current->diff($wanted) as $id) {
            $category = CatalogueCategory::find($id);
            if ($category !== null) {
                // Refuses the canonical one on its own; the filter above already kept it in `$wanted`.
                CategoryMembership::remove($category, [$product]);
            }
        }
    }
}
