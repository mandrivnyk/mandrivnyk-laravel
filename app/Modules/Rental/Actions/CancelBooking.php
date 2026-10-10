<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\BookingNotCancellable;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-169 / ADR 0010 + 0013: the client backed out. The only code that sets {@see BookingStatus::Cancelled}.
 *
 * Allowed from `request`, `verbal` and `paid`: the ladder of ADR 0010 gives these no physical
 * occupation, at most a unit set aside by {@see PinUnit}. Refused from `issued` (the thing is out and
 * comes back by {@see ReceiveBooking}, ADR 0010 "фізична зайнятість"), from `returned` (history), and
 * whenever the booking still has an issued, uninspected occupancy, whatever its status says.
 * An already cancelled booking writes nothing and returns null.
 *
 * One transaction: the booking into `cancelled`, a booking event (actor, time, from, to, the reason in
 * `note`), and the pins of the booking deleted so the units are free again, each with an `unpinned`
 * event of the unit. The booking row stays: a cancelled booking is history, and what was demanded
 * stays visible. Nothing here touches the order or its status (P-84: two ladders).
 *
 * P-183: the cancellation has a KIND ({@see CancellationKind}), stored on the booking, because the money
 * rule depends on it and the free text cannot be read by code. The reason stays beside it. Nothing here
 * touches money: a refund is {@see RefundBooking}, and only after a `force_majeure` cancellation. The
 * kind of a booking already cancelled is not rewritten by a second call.
 *
 * P-187: the order gets an event of its own (kind and reason), unless the caller says its own event already
 * tells it ({@see AnswerReplacement} on a declined offer).
 *
 * Deposit: none is possible here by construction. A deposit comes with the issue, and this refuses
 * everything that is or was issued; CancelBookingDepositInvariantTest guards the two rules together.
 */
final class CancelBooking
{
    /** The `note` column is 255. */
    public const MAX_REASON = 255;

    /** @return RentalBookingEvent|null the event written, null when the booking was already cancelled */
    public function __invoke(RentalBooking $booking, User $actor, CancellationKind $kind, string $reason, bool $writeOrderEvent = true): ?RentalBookingEvent
    {
        if (! $booking->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Cancelling needs a stored booking and actor.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw BookingNotCancellable::reasonMissing();
        }
        if (mb_strlen($reason) > self::MAX_REASON) {
            throw BookingNotCancellable::reasonTooLong(self::MAX_REASON);
        }

        return DB::transaction(function () use ($booking, $actor, $kind, $reason, $writeOrderEvent): ?RentalBookingEvent {
            $current = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());

            if ($current->status === BookingStatus::Cancelled) {
                $booking->setRawAttributes($current->getAttributes(), true);

                return null;
            }
            if (! in_array($current->status, [BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid], true)) {
                throw BookingNotCancellable::notWithdrawable($current->status->value);
            }

            $rows = Occupancy::query()->where('booking_id', $current->getKey())
                ->where('cause', OccupancyCause::Booking->value)->whereNull('actual_to')
                ->orderBy('id')->lockForUpdate()->get();
            if ($rows->contains(fn (Occupancy $o) => $o->actual_from !== null)) {
                throw BookingNotCancellable::notWithdrawable('issued');
            }

            $now = now();
            foreach ($rows->whereNotNull('fleet_unit_id') as $row) {
                $unit = FleetUnit::query()->lockForUpdate()->findOrFail($row->fleet_unit_id);
                FleetUnitEvent::create([
                    'fleet_unit_id' => $unit->getKey(),
                    'actor_id' => $actor->getKey(),
                    'location_id' => $unit->current_location_id,
                    'type' => FleetUnitEventType::Unpinned,
                    'occurred_at' => $now,
                    'from_status' => $unit->status,
                    'to_status' => $unit->status,
                    'note' => "Booking #{$current->getKey()} cancelled",
                ]);
            }
            Occupancy::query()->whereKey($rows->pluck('id')->all())->delete();

            $event = RentalBookingEvent::create([
                'booking_id' => $current->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $current->pickup_location_id,
                'from_status' => $current->status,
                'to_status' => BookingStatus::Cancelled,
                'occurred_at' => $now,
                'note' => $reason,
            ]);
            $current->status = BookingStatus::Cancelled;
            $current->cancellation_kind = $kind;
            $current->save();

            // P-187: the order's card is what a person reads; the kind and the reason must be there, not only on the issuance screen.
            if ($writeOrderEvent && $current->order_id !== null) {
                OrderEvent::create([
                    'order_id' => $current->order_id,
                    'type' => OrderEventType::BookingCancelled,
                    'actor_id' => $actor->getKey(),
                    'occurred_at' => $now,
                    'note' => mb_substr("Бронь #{$current->getKey()} скасовано. {$kind->label()}: {$reason}", 0, 255),
                ]);
            }

            $booking->setRawAttributes($current->getAttributes(), true);

            return $event;
        });
    }
}
