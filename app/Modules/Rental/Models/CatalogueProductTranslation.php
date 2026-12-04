<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Каталог".
 */
#[Fillable(['catalogue_product_id', 'locale', 'name', 'item_name', 'summary', 'description', 'kit', 'seo_title', 'seo_description'])]
class CatalogueProductTranslation extends Model
{
    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }
}
