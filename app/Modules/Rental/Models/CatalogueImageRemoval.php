<?php

namespace App\Modules\Rental\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Слід видалення зображень" (P-53).
 *
 * `legacy_id` is the id of the removed `shop_product_images` row in legacy
 * (not a foreign key: the `catalogue_images` row is gone). `removed_by` is
 * null when the removal had no person (ADR 0013) or the person was deleted.
 */
#[Fillable(['legacy_id', 'removed_at', 'removed_by'])]
class CatalogueImageRemoval extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'legacy_id' => 'integer',
            'removed_at' => 'datetime',
        ];
    }

    public function remover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }
}
