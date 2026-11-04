<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Каталог": category translations,
 * same shape as catalogue_product_translations.
 */
#[Fillable(['catalogue_category_id', 'locale', 'name', 'short_name', 'summary', 'description', 'seo_title', 'seo_description', 'seo_keywords'])]
class CatalogueCategoryTranslation extends Model
{
    public function category(): BelongsTo
    {
        return $this->belongsTo(CatalogueCategory::class, 'catalogue_category_id');
    }
}
