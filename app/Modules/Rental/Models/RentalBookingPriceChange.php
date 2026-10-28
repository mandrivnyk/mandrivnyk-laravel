<?php

namespace App\Modules\Rental\Models;

use App\Models\User;
use App\Modules\Rental\Actions\ExtendBooking;
use App\Modules\Rental\Actions\ReplaceBookedGear;
use App\Modules\Rental\Enums\PriceChangeReason;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P-196: a fact that a booking's sum changed: was, now, why, by whom, when (ADR 0013). Written by
 * {@see ReplaceBookedGear} and {@see ExtendBooking}.
 * The ceiling of a refund after a replacement is computed from these rows, never from `total_price`
 * (overwritten) or from a note (rounded text).
 */
#[Fillable(['booking_id', 'was_total', 'now_total', 'reason', 'actor_id', 'changed_at'])]
class RentalBookingPriceChange extends Model
{
    protected static function booted(): void
    {
        static::saving(function (RentalBookingPriceChange $change): void {
            if ($change->actor_id === null) {
                throw new LogicException('A change of a sum is a fact of a person (P-196, ADR 0013).');
            }
        });
    }

    protected function casts(): array
    {
        return ['reason' => PriceChangeReason::class, 'changed_at' => 'datetime'];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(RentalBooking::class, 'booking_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
