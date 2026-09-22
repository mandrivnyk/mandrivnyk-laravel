<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Каталог".
 */
#[Fillable(['rental_product_id', 'locale', 'name', 'summary', 'description', 'seo_title', 'seo_description'])]
class RentalProductTranslation extends Model
{
    public function product(): BelongsTo
    {
        return $this->belongsTo(RentalProduct::class, 'rental_product_id');
    }
}
