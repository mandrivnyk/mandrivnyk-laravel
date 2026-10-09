<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Exceptions\RefundRefused;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingOffer;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-183: we cannot issue what was booked and the manager offers other gear. Recorded: what was offered
 * (his words), when, by whom, and an event of the order with the actor (ADR 0013). The booking itself,
 * its dates, price and pins, is NOT touched: an offer is a statement until the client answers.
 *
 * Offered only while the booking can still be cancelled (request, verbal, paid) and has no unanswered
 * offer.
 */
final class OfferReplacement
{
    /** The `offered` column is 255. */
    public const MAX_OFFERED = 255;

    public function __invoke(RentalBooking $booking, User $actor, string $offered): RentalBookingOffer
    {
        if (! $booking->exists || ! $actor->exists) {
            throw new InvalidArgumentException('An offer is made for a stored booking by a stored actor.');
        }
        $offered = trim($offered);
        if ($offered === '') {
            throw RefundRefused::offerNeedsWords();
        }
        if (mb_strlen($offered) > self::MAX_OFFERED) {
            throw RefundRefused::noteTooLong(self::MAX_OFFERED);
        }

        return DB::transaction(function () use ($booking, $actor, $offered): RentalBookingOffer {
            $current = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());
            if (! in_array($current->status, [BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid], true)) {
                throw RefundRefused::notOfferable($current->status->value);
            }
            if (RentalBookingOffer::query()->where('booking_id', $current->getKey())->whereNull('answer')->exists()) {
                throw RefundRefused::offerAlreadyOpen();
            }

            $now = now();
            $offer = RentalBookingOffer::create([
                'booking_id' => $current->getKey(),
                'offered' => $offered,
                'offered_at' => $now,
                'offered_by' => $actor->getKey(),
            ]);

            OrderEvent::create([
                'order_id' => $current->order_id,
                'type' => OrderEventType::OfferMade,
                'actor_id' => $actor->getKey(),
                'occurred_at' => $now,
                'note' => "Бронь #{$current->getKey()}: {$offered}. Форсмажор, від нас це не залежало.",
            ]);

            return $offer;
        });
    }
}
