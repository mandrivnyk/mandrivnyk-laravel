<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Enums\VariantCondition;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/architecture/rental-schema.md, "Варіанти товару" (P-14, ADR 0021).
 *
 * A product's variants: exactly one is normally `used` and that is the one
 * rented out (the rest are `new`) — but the schema does not forbid several
 * (measured 2026-09-24: two-to-four `used` variants in 13 of 183 products).
 * `article` and `barcode` are both optional and independent identifiers.
 */
#[Fillable([
    'catalogue_product_id', 'condition', 'article', 'barcode',
    'price', 'is_available', 'sort', 'legacy_id',
])]
class CatalogueProductVariant extends Model
{
    protected function casts(): array
    {
        return [
            'condition' => VariantCondition::class,
            'price' => 'decimal:2',
            'is_available' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(CatalogueVariantTranslation::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(CatalogueVariantStock::class);
    }

    public function supplierStocks(): HasMany
    {
        return $this->hasMany(CatalogueVariantSupplierStock::class);
    }
}
