<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\OfferAnswer;
use App\Modules\Rental\Exceptions\RefundRefused;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingOffer;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-183: the client answered an offer of other gear; the manager records the answer.
 *
 * Declined: in the same transaction the booking is cancelled by {@see CancelBooking} with kind
 * {@see CancellationKind::ForceMajeure}, the only kind that allows a refund. If the cancellation is
 * refused (the thing is out), nothing is recorded. The refund itself is NOT made here: whether and how
 * much is the manager's call ({@see RefundBooking}).
 *
 * Accepted: only the answer is recorded. The booking is not changed, see the report of P-183: what
 * "changing what the booking is for" does to price, deposit and pins is not decided.
 */
final class AnswerReplacement
{
    public function __invoke(RentalBookingOffer $offer, OfferAnswer $answer, User $actor): RentalBookingOffer
    {
        if (! $offer->exists || ! $actor->exists) {
            throw new InvalidArgumentException('An answer is recorded for a stored offer by a stored actor.');
        }

        return DB::transaction(function () use ($offer, $answer, $actor): RentalBookingOffer {
            $current = RentalBookingOffer::query()->lockForUpdate()->findOrFail($offer->getKey());
            if ($current->answer !== null) {
                throw RefundRefused::offerAlreadyAnswered();
            }
            $booking = RentalBooking::query()->lockForUpdate()->findOrFail($current->booking_id);
            if (! in_array($booking->status, [BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid], true)) {
                throw RefundRefused::notOfferable($booking->status->value);
            }

            $now = now();
            if ($answer === OfferAnswer::Declined) {
                app(CancelBooking::class)($booking, $actor, CancellationKind::ForceMajeure, mb_substr("Клієнт відмовився від заміни: {$current->offered}", 0, CancelBooking::MAX_REASON));
            }

            $current->answer = $answer;
            $current->answered_at = $now;
            $current->answered_by = $actor->getKey();
            $current->save();

            OrderEvent::create([
                'order_id' => $booking->order_id,
                'type' => $answer === OfferAnswer::Accepted ? OrderEventType::OfferAccepted : OrderEventType::OfferDeclined,
                'actor_id' => $actor->getKey(),
                'occurred_at' => $now,
                'note' => "Бронь #{$booking->getKey()}: {$current->offered}".($answer === OfferAnswer::Declined ? '. Бронь скасовано як форсмажор.' : ''),
            ]);

            $offer->setRawAttributes($current->getAttributes(), true);

            return $offer;
        });
    }
}
