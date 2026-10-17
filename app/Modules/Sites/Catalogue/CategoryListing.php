<?php

namespace App\Modules\Sites\Catalogue;

use App\Modules\Rental\Models\CatalogueCategory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-305: which products and which subcategories a category page lists. Ports legacy's
 * `shopProductsCollection::categoryPrepare()` and `shopCategoryModel::getSubcategories()`.
 *
 * **Products.** The published ones (`is_published`, legacy `p.status = 1`) linked to the category
 * through `catalogue_category_product`. When the category carries `includes_subcategory_products`
 * (legacy `include_sub_categories`, 6 of the 56 active ones, measured 2026-10-17) the products of
 * *every* descendant join the list, as legacy does: `descendants($category, true)` there has no
 * status filter, so an inactive descendant's products count too. A product linked to several of
 * these categories is listed once. Order: the link's `sort`, then the product id - legacy
 * `shop_category_products.sort ASC`; no category in legacy carries `sort_products`, so there is
 * no other order to port (the dump of 2026-09-14: NULL in all 61 rows).
 *
 * **Subcategories.** The direct, active children (legacy `status = 1`), minus the closed ones
 * ({@see self::closedSlugs()}): production closes them (`status = 0`), and a link to a page that
 * answers 301 would be a link to nowhere. Order: `sort`, then id. Legacy orders by the
 * nested-set `left_key`, which is not carried over (see the P-305 report).
 */
final class CategoryListing
{
    public function __construct(private readonly CatalogueCategory $category) {}

    /**
     * @return list<int> the category and, when it includes them, all its descendants
     */
    public function categoryIds(): array
    {
        $ids = [$this->category->id];

        if (! $this->category->includes_subcategory_products) {
            return $ids;
        }

        $frontier = $ids;
        while ($frontier !== []) {
            $frontier = CatalogueCategory::query()->whereIn('parent_id', $frontier)->pluck('id')->all();
            $ids = [...$ids, ...$frontier];
        }

        return $ids;
    }

    /**
     * @return Collection<int, int> product ids, in listing order
     */
    public function productIds(): Collection
    {
        return DB::table('catalogue_category_product as link')
            ->join('catalogue_products as product', 'product.id', '=', 'link.catalogue_product_id')
            ->whereIn('link.catalogue_category_id', $this->categoryIds())
            ->where('product.is_published', true)
            ->groupBy('product.id')
            ->orderByRaw('MIN(link.sort)')
            ->orderBy('product.id')
            ->pluck('product.id')
            ->map(static fn ($id) => (int) $id);
    }

    /**
     * @return Collection<int, CatalogueCategory>
     */
    public function subcategories(): Collection
    {
        return CatalogueCategory::query()
            ->with(['translations', 'image'])
            ->where('parent_id', $this->category->id)
            ->where('is_active', true)
            ->whereNotIn('slug', self::closedSlugs())
            ->orderBy('sort')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return list<string>
     */
    public static function closedSlugs(): array
    {
        return array_values((array) config('sites.prokat.closed_categories'));
    }
}
