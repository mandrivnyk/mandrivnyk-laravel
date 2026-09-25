<?php

namespace App\Modules\Rental\Models;

use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Варіанти товару" / "Запас" (P-14).
 *
 * Availability **at a supplier**: variant x supplier. Not our stock — a
 * supplier's item has to be ordered, not pulled off a shelf, which is why
 * this is a separate table from `CatalogueVariantStock` rather than the
 * same table with a flag.
 */
#[Fillable(['catalogue_product_variant_id', 'supplier_id', 'quantity', 'synced_at'])]
class CatalogueVariantSupplierStock extends Model
{
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(CatalogueProductVariant::class, 'catalogue_product_variant_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
