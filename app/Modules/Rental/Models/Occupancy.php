<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Enums\OccupancyCause;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Зайнятість" (ADR 0011): the physical
 * counterpart to `rental_bookings`. `fleet_unit_id` is nullable until
 * issue, `booking_id` is nullable for servicing rows that have no booking.
 */
#[Fillable([
    'catalogue_product_id', 'fleet_unit_id', 'location_id', 'cause', 'booking_id',
    'planned_from', 'planned_to', 'actual_from', 'actual_to', 'note',
])]
class Occupancy extends Model
{
    protected function casts(): array
    {
        return [
            'cause' => OccupancyCause::class,
            'planned_from' => 'date',
            'planned_to' => 'date',
            'actual_from' => 'datetime',
            'actual_to' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }

    public function fleetUnit(): BelongsTo
    {
        return $this->belongsTo(FleetUnit::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(RentalBooking::class, 'booking_id');
    }
}
