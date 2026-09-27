<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/tasks/P-31-attribute-schema.md.
 */
#[Fillable(['catalogue_attribute_id', 'locale', 'name'])]
class CatalogueAttributeTranslation extends Model
{
    public function attribute(): BelongsTo
    {
        return $this->belongsTo(CatalogueAttribute::class, 'catalogue_attribute_id');
    }
}
