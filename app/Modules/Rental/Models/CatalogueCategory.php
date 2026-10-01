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
#[Fillable(['parent_id', 'sort', 'is_active', 'legacy_id', 'slug'])]
class CatalogueCategory extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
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
