<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/tasks/P-31-attribute-schema.md.
 */
#[Fillable(['catalogue_product_type_id', 'locale', 'name'])]
class CatalogueProductTypeTranslation extends Model
{
    public function type(): BelongsTo
    {
        return $this->belongsTo(CatalogueProductType::class, 'catalogue_product_type_id');
    }
}
