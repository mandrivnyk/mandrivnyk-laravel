<?php

namespace App\Modules\Rental\Models;

use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/architecture/rental-schema.md, "Бронювання" (ADR 0013): `actor_id`
 * is nullable for system-driven transitions.
 */
#[Fillable(['booking_id', 'actor_id', 'location_id', 'from_status', 'to_status', 'occurred_at', 'note'])]
class RentalBookingEvent extends Model
{
    protected function casts(): array
    {
        return [
            'from_status' => BookingStatus::class,
            'to_status' => BookingStatus::class,
            'occurred_at' => 'datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(RentalBooking::class, 'booking_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
