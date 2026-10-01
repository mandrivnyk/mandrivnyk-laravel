<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Зображення категорії" (P-51).
 *
 * One picture per category (UNIQUE `catalogue_category_id`). Exposes `path`,
 * `width` and `height` like `CatalogueImage`, which is all
 * `<x-catalogue.picture>` reads. `source` is `original` or `derivative`
 * (the original is lost, `path` is a copy of the legacy public derivative).
 */
#[Fillable([
    'catalogue_category_id', 'path', 'original_filename', 'ext',
    'width', 'height', 'size', 'source', 'legacy_id',
])]
class CatalogueCategoryImage extends Model
{
    public const SOURCE_ORIGINAL = 'original';

    public const SOURCE_DERIVATIVE = 'derivative';

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'size' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CatalogueCategory::class, 'catalogue_category_id');
    }
}
