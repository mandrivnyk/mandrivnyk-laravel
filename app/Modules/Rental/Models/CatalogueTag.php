<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/tasks/P-92-product-tags-keywords.md. A tag is its own entity; its name
 * lives in `translations()`. No normalisation anywhere: two tags that differ
 * only by case or accent are two rows, as in legacy.
 */
#[Fillable(['legacy_id'])]
class CatalogueTag extends Model
{
    public function translations(): HasMany
    {
        return $this->hasMany(CatalogueTagTranslation::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(CatalogueProduct::class, 'catalogue_product_tag', 'catalogue_tag_id', 'catalogue_product_id');
    }
}
