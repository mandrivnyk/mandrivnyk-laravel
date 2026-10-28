<?php

namespace App\Modules\Rental\Models;

use App\Models\User;
use App\Modules\Rental\Actions\AnswerReplacement;
use App\Modules\Rental\Actions\OfferReplacement;
use App\Modules\Rental\Enums\OfferAnswer;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P-183: other gear offered instead of the booked one, and what the client answered. `offered` is
 * the manager's words: the offer is a statement, not a link to a stock position.
 * Written only by {@see OfferReplacement} and
 * {@see AnswerReplacement}.
 */
#[Fillable(['booking_id', 'offered', 'offered_at', 'offered_by', 'answer', 'answered_at', 'answered_by'])]
class RentalBookingOffer extends Model
{
    protected function casts(): array
    {
        return ['offered_at' => 'datetime', 'answered_at' => 'datetime', 'answer' => OfferAnswer::class];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(RentalBooking::class, 'booking_id');
    }

    public function offeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'offered_by');
    }

    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }
}
