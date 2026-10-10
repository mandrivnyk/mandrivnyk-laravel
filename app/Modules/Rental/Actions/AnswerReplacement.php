<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\OfferAnswer;
use App\Modules\Rental\Exceptions\RefundRefused;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingOffer;
use Carbon\CarbonInterface;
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
 * Accepted: the answer is recorded, and when the manager names the model that the client agreed to
 * (`$replacement`), in the same transaction the booking becomes a booking of that model, see
 * {@see ReplaceBookedGear} (P-187): same row, money recounted by today's rules, old pins let go. If that
 * is refused (a unit already out, no tariff), the answer is not recorded either. With no model named only
 * the answer is recorded, as in P-183: the offer is the manager's words, not a link to a stock position,
 * so the model cannot be read from it.
 */
final class AnswerReplacement
{
    public function __invoke(RentalBookingOffer $offer, OfferAnswer $answer, User $actor, ?CatalogueProduct $replacement = null, ?CarbonInterface $newDateTo = null): RentalBookingOffer
    {
        if (! $offer->exists || ! $actor->exists) {
            throw new InvalidArgumentException('An answer is recorded for a stored offer by a stored actor.');
        }

        if ($answer === OfferAnswer::Declined && ($replacement !== null || $newDateTo !== null)) {
            throw new InvalidArgumentException('A declined offer changes nothing, so it names no replacement.');
        }
        if ($replacement === null && $newDateTo !== null) {
            throw new InvalidArgumentException('A new date goes with a replacement.');
        }

        return DB::transaction(function () use ($offer, $answer, $actor, $replacement, $newDateTo): RentalBookingOffer {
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
                app(CancelBooking::class)($booking, $actor, CancellationKind::ForceMajeure, mb_substr("Клієнт відмовився від заміни: {$current->offered}", 0, CancelBooking::MAX_REASON), writeOrderEvent: false);
            }
            $replaced = $answer === OfferAnswer::Accepted && $replacement !== null
                ? app(ReplaceBookedGear::class)($booking, $replacement, $actor, $current->offered, $newDateTo)
                : null;

            $current->answer = $answer;
            $current->answered_at = $now;
            $current->answered_by = $actor->getKey();
            $current->save();

            OrderEvent::create([
                'order_id' => $booking->order_id,
                'type' => $answer === OfferAnswer::Accepted ? OrderEventType::OfferAccepted : OrderEventType::OfferDeclined,
                'actor_id' => $actor->getKey(),
                'occurred_at' => $now,
                'note' => $replaced === null
                    ? "Бронь #{$booking->getKey()}: {$current->offered}".($answer === OfferAnswer::Declined ? '. Бронь скасовано як форсмажор.' : '')
                    : mb_substr("Форсмажор, бронь #{$booking->getKey()} переведено на «{$replaced->newName}» (було «{$replaced->oldName}»): сума {$this->grn($replaced->wasTotal)} -> {$this->grn($replaced->nowTotal)} грн, застава {$this->deposit($replaced->wasDeposit)} -> {$this->deposit($replaced->nowDeposit)}, знято закріплених речей: {$replaced->unpinned}. Запропоновано: {$current->offered}", 0, 255),
            ]);

            $offer->setRawAttributes($current->getAttributes(), true);

            return $offer;
        });
    }

    private function grn(string $amount): string
    {
        return number_format((float) $amount, 0, '.', ' ');
    }

    private function deposit(?string $amount): string
    {
        return $amount === null ? 'невідома' : $this->grn($amount).' грн';
    }
}
