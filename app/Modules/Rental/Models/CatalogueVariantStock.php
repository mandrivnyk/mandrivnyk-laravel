<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Варіанти товару" / "Запас" (P-14).
 *
 * **Our own** stock: variant x location. Kept apart from
 * `CatalogueVariantSupplierStock` — see that model's docblock.
 */
#[Fillable(['catalogue_product_variant_id', 'location_id', 'quantity'])]
class CatalogueVariantStock extends Model
{
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(CatalogueProductVariant::class, 'catalogue_product_variant_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
