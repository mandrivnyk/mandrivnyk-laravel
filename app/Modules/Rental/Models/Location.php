<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Enums\LocationRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/architecture/rental-schema.md, "Локації".
 */
#[Fillable(['code', 'name', 'role', 'address', 'is_active', 'legacy_id'])]
class Location extends Model
{
    protected function casts(): array
    {
        return [
            'role' => LocationRole::class,
            'is_active' => 'boolean',
        ];
    }

    public function fleetUnits(): HasMany
    {
        return $this->hasMany(FleetUnit::class, 'current_location_id');
    }

    public function occupancies(): HasMany
    {
        return $this->hasMany(Occupancy::class);
    }

    public function pickupBookings(): HasMany
    {
        return $this->hasMany(RentalBooking::class, 'pickup_location_id');
    }

    public function returnBookings(): HasMany
    {
        return $this->hasMany(RentalBooking::class, 'return_location_id');
    }
}
