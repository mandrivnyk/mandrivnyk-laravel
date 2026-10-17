<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/tasks/P-309-collections-and-related-products.md. A named list of products
 * (legacy `shop_set`); `slug` equals the legacy id, which is a string.
 */
#[Fillable(['legacy_id', 'slug', 'sort', 'created_at', 'updated_at'])]
class CatalogueCollection extends Model
{
    public function translations(): HasMany
    {
        return $this->hasMany(CatalogueCollectionTranslation::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(CatalogueCollectionProduct::class)->orderBy('sort');
    }
}
