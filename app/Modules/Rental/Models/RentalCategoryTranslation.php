<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Каталог": category translations,
 * same shape as rental_product_translations.
 */
#[Fillable(['rental_category_id', 'locale', 'name', 'summary', 'description', 'seo_title', 'seo_description'])]
class RentalCategoryTranslation extends Model
{
    public function category(): BelongsTo
    {
        return $this->belongsTo(RentalCategory::class, 'rental_category_id');
    }
}
