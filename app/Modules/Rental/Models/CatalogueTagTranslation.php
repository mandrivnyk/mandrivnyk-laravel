<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/tasks/P-92-product-tags-keywords.md.
 */
#[Fillable(['catalogue_tag_id', 'locale', 'name'])]
class CatalogueTagTranslation extends Model
{
    public function tag(): BelongsTo
    {
        return $this->belongsTo(CatalogueTag::class, 'catalogue_tag_id');
    }
}
