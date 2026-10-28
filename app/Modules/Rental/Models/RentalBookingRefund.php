<?php

namespace App\Modules\Rental\Models;

use App\Models\User;
use App\Modules\Rental\Actions\RefundBooking;
use App\Modules\Rental\Enums\RefundReason;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P-183: a fact that money for a cancelled booking was given back: how much, when, by whom.
 * Not a payment and not a posting: nothing in the system records what was received, so there is
 * nothing to reverse. Written only by {@see RefundBooking}, and never
 * without a person.
 */
#[Fillable(['booking_id', 'amount', 'refunded_at', 'refunded_by', 'reason', 'note'])]
class RentalBookingRefund extends Model
{
    protected static function booted(): void
    {
        static::saving(function (RentalBookingRefund $refund): void {
            if ($refund->refunded_by === null) {
                throw new LogicException('A refund is a fact of a person (P-183, ADR 0013).');
            }
        });
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'refunded_at' => 'datetime', 'reason' => RefundReason::class];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(RentalBooking::class, 'booking_id');
    }

    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }
}
