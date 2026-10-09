<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Exceptions\RefundRefused;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingRefund;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-183: money for a cancelled booking was given back. A FACT with a person, not a payment: how much
 * (named by the manager, never derived from the booking), when, by whom. Nothing is reversed, because
 * the system never recorded a payment, and no balance is kept.
 *
 * Allowed only after a cancellation whose kind allows it ({@see \App\Modules\Rental\Enums\CancellationKind::allowsRefund}),
 * i.e. force majeure. A client who backed out gets nothing back, and a cancellation with no recorded
 * kind (made before P-183) is unknown, so it gets nothing recorded either. Never called by anything but
 * a person: no rule in the system returns money by itself.
 *
 * Several refunds against one booking are allowed (a partial one, then the rest); no ceiling is applied,
 * because the card names none. One transaction: the row and the event of the order with the actor (ADR 0013).
 */
final class RefundBooking
{
    /** The `note` column is 255. */
    public const MAX_NOTE = 255;

    public function __invoke(RentalBooking $booking, User $actor, float $amount, ?string $note = null): RentalBookingRefund
    {
        if (! $booking->exists || ! $actor->exists) {
            throw new InvalidArgumentException('A refund is recorded for a stored booking by a stored actor.');
        }
        if ($amount <= 0) {
            throw RefundRefused::amountMissing();
        }
        $note = $note === null ? null : trim($note);
        $note = $note === '' ? null : $note;
        if ($note !== null && mb_strlen($note) > self::MAX_NOTE) {
            throw RefundRefused::noteTooLong(self::MAX_NOTE);
        }

        return DB::transaction(function () use ($booking, $actor, $amount, $note): RentalBookingRefund {
            $current = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());
            if ($current->status !== BookingStatus::Cancelled) {
                throw RefundRefused::notCancelled($current->status->value);
            }
            if ($current->cancellation_kind === null || ! $current->cancellation_kind->allowsRefund()) {
                throw RefundRefused::kindDoesNotAllow($current->cancellation_kind?->value);
            }

            $now = now();
            $refund = RentalBookingRefund::create([
                'booking_id' => $current->getKey(),
                'amount' => round($amount, 2),
                'refunded_at' => $now,
                'refunded_by' => $actor->getKey(),
                'note' => $note,
            ]);

            OrderEvent::create([
                'order_id' => $current->order_id,
                'type' => OrderEventType::MoneyRefunded,
                'actor_id' => $actor->getKey(),
                'occurred_at' => $now,
                'note' => "Бронь #{$current->getKey()}: ".OrderCardPresenter::money($amount).($note === null ? '' : ". {$note}"),
            ]);

            return $refund;
        });
    }
}
