<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * docs/architecture/rental-schema.md, "Каталог".
 *
 * `products()` is the many-to-many set via `catalogue_category_product`
 * (ADR 0016), not the products for which this category is canonical —
 * nothing in the codebase read the old `hasMany` reading of `products()`
 * before P-05 repurposed it (see the port report).
 */
#[Fillable(['parent_id', 'sort', 'tree_order', 'price_table_order', 'is_active', 'legacy_id', 'slug', 'icon', 'icon_image', 'includes_subcategory_products', 'show_on_homepage'])]
class CatalogueCategory extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'includes_subcategory_products' => 'boolean',
            'show_on_homepage' => 'boolean',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function image(): HasOne
    {
        return $this->hasOne(CatalogueCategoryImage::class);
    }

    public function translations(): HasMany
    {
        return $this->hasMany(CatalogueCategoryTranslation::class);
    }

    /**
     * P-90: the filters of this category, in the order legacy lists them
     * (`catalogue_category_filter.sort`). Links to characteristics, not copies.
     */
    public function filters(): BelongsToMany
    {
        return $this->belongsToMany(CatalogueAttribute::class, 'catalogue_category_filter', 'catalogue_category_id', 'catalogue_attribute_id')
            ->withPivot('sort')
            ->orderBy('catalogue_category_filter.sort');
    }

    /**
     * The full set of products in this category, ordered by the pivot's
     * `sort` then by product id — this is the ordering the storefront
     * category listing is built from.
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(CatalogueProduct::class, 'catalogue_category_product', 'catalogue_category_id', 'catalogue_product_id')
            ->withPivot('sort')
            ->orderBy('catalogue_category_product.sort')
            ->orderBy('catalogue_products.id');
    }
}
