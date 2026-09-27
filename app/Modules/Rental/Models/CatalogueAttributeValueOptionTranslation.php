<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/tasks/P-31-attribute-schema.md.
 */
#[Fillable(['catalogue_attribute_value_option_id', 'locale', 'value'])]
class CatalogueAttributeValueOptionTranslation extends Model
{
    public function option(): BelongsTo
    {
        return $this->belongsTo(CatalogueAttributeValueOption::class, 'catalogue_attribute_value_option_id');
    }
}
