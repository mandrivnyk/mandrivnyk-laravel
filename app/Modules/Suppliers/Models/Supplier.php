<?php

namespace App\Modules\Suppliers\Models;

use App\Modules\Rental\Models\CatalogueVariantSupplierStock;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/architecture/rental-schema.md, "Варіанти товару" / "Запас" (P-14).
 *
 * Six rows in the legacy: "Власний склад", Terra Incognita, Gorgany, Elan,
 * Travel Extreme, Tramp.
 */
#[Fillable(['code', 'name', 'is_active', 'legacy_id'])]
class Supplier extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function variantStocks(): HasMany
    {
        return $this->hasMany(CatalogueVariantSupplierStock::class);
    }
}
