<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Enums\ProductCondition;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * docs/architecture/rental-schema.md, "Каталог".
 *
 * `slug` lives here rather than on the translation (ADR 0009: the address
 * is shared between locales). `store_product_id` has no FK constraint —
 * the Store module's products table does not exist in this codebase yet.
 */
#[Fillable([
    'rental_category_id', 'slug', 'article', 'status', 'condition',
    'min_rental_days', 'max_quantity', 'servicing_days', 'deposit_amount',
    'price', 'used_price', 'store_product_id', 'legacy_id',
])]
class RentalProduct extends Model
{
    protected function casts(): array
    {
        return [
            'condition' => ProductCondition::class,
            'deposit_amount' => 'decimal:2',
            'price' => 'decimal:2',
            'used_price' => 'decimal:2',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(RentalCategory::class, 'rental_category_id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(RentalProductTranslation::class);
    }

    public function tariff(): HasOne
    {
        return $this->hasOne(RentalTariff::class);
    }

    public function fleetUnits(): HasMany
    {
        return $this->hasMany(FleetUnit::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(RentalBooking::class);
    }

    public function occupancies(): HasMany
    {
        return $this->hasMany(Occupancy::class);
    }
}
