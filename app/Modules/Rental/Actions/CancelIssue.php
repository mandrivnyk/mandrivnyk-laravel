<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\IssueCancelRefused;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-232 / ADR 0013: the issue was a mistake. A fact about us, not about the client: the thing never
 * left, so this is not a return ({@see ReceiveBooking}) and not a cancellation of the booking.
 * The reason is required and goes into the notes after {@see self::MARKER}.
 *
 * What {@see IssueUnit} did is undone exactly, and which of its two paths it took is read from the
 * journal, never guessed:
 *  - the unit had been pinned to this booking before the issue (the last `pinned`/`unpinned` event of
 *    the unit for this booking before the issue event says `pinned`): the issue only filled
 *    `actual_from` on the pin's row, so the row stays and goes back to a pin (`actual_from` empty);
 *  - it had not: the issue created the row, so the row is deleted. It did not close, because it
 *    never happened.
 * The issue event is found by the row's `actual_from`, which IssueUnit writes with the same `now()`.
 *
 * The booking goes back to the status it was issued from (`from_status` of its last event into
 * `issued`) once no other unit of it is out; with units still out it stays `issued`, as IssueUnit
 * writes no booking event for the second unit.
 *
 * Refused, in words: a booking not `issued`, a unit not out under it, a unit on a road, a held
 * deposit on the order, and a history that does not say how to go back. Nothing is closed instead.
 */
final class CancelIssue
{
    public const MARKER = 'Видачу скасовано: ';

    /** The note column is 255; the reason leaves room for the marker. */
    public const MAX_REASON = 200;

    public function __invoke(RentalBooking $booking, FleetUnit $unit, User $actor, string $reason): FleetUnitEvent
    {
        $reason = trim($reason);
        if (! $booking->exists || ! $unit->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Cancelling an issue needs a stored booking, unit and actor.');
        }
        if ($reason === '') {
            throw IssueCancelRefused::reasonMissing();
        }
        if (mb_strlen($reason) > self::MAX_REASON) {
            throw IssueCancelRefused::reasonTooLong(self::MAX_REASON);
        }

        return DB::transaction(function () use ($booking, $unit, $actor, $reason): FleetUnitEvent {
            $current = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());
            $currentUnit = FleetUnit::query()->lockForUpdate()->findOrFail($unit->getKey());

            if ($current->status !== BookingStatus::Issued) {
                throw IssueCancelRefused::notIssued();
            }

            $row = Occupancy::query()->where('booking_id', $current->getKey())
                ->where('cause', OccupancyCause::Booking->value)
                ->where('fleet_unit_id', $currentUnit->getKey())
                ->whereNotNull('actual_from')->whereNull('actual_to')->orderBy('id')->lockForUpdate()->first();
            if ($row === null) {
                throw IssueCancelRefused::unitNotIssued($currentUnit->inventory_no);
            }

            $onTheRoad = Occupancy::query()->where('fleet_unit_id', $currentUnit->getKey())
                ->whereIn('cause', array_map(fn (OccupancyCause $c) => $c->value, OccupancyCause::transit()))
                ->whereNull('actual_to')->exists();
            if ($onTheRoad) {
                throw IssueCancelRefused::onTheRoad($currentUnit->inventory_no);
            }

            if ($current->order_id !== null && Deposit::query()->where('order_id', $current->order_id)->where('status', DepositStatus::Held->value)->exists()) {
                throw IssueCancelRefused::depositHeld();
            }

            $wasPinned = $this->wasPinned($current, $currentUnit, $row);

            $othersOut = Occupancy::query()->where('booking_id', $current->getKey())
                ->where('cause', OccupancyCause::Booking->value)
                ->whereNotNull('actual_from')->whereNull('actual_to')->where('id', '!=', $row->getKey())->exists();
            $back = null;
            if (! $othersOut) {
                $back = $this->statusBeforeIssue($current);
            }

            $now = now();
            $note = self::MARKER.$reason;

            if ($wasPinned) {
                $row->update(['actual_from' => null]);
            } else {
                $row->delete();
            }

            $event = FleetUnitEvent::create([
                'fleet_unit_id' => $currentUnit->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $currentUnit->current_location_id,
                'type' => FleetUnitEventType::IssueCancelled,
                'occurred_at' => $now,
                'from_status' => $currentUnit->status,
                'to_status' => $currentUnit->status,
                'note' => $note,
            ]);

            if ($back !== null) {
                RentalBookingEvent::create([
                    'booking_id' => $current->getKey(),
                    'actor_id' => $actor->getKey(),
                    'location_id' => $current->pickup_location_id,
                    'from_status' => BookingStatus::Issued,
                    'to_status' => $back,
                    'occurred_at' => $now,
                    'note' => $note,
                ]);
                $current->status = $back;
                $current->save();
            }

            $booking->setRawAttributes($current->getAttributes(), true);

            return $event;
        });
    }

    /** Whether the row the issue filled was a pin of this very booking, read from the unit's journal. */
    private function wasPinned(RentalBooking $booking, FleetUnit $unit, Occupancy $row): bool
    {
        $issue = FleetUnitEvent::query()->where('fleet_unit_id', $unit->getKey())
            ->where('type', FleetUnitEventType::Issued->value)
            ->where('occurred_at', $row->actual_from)->orderByDesc('id')->first();
        if ($issue === null) {
            throw IssueCancelRefused::noIssueRecord($unit->inventory_no);
        }

        $last = FleetUnitEvent::query()->where('fleet_unit_id', $unit->getKey())
            ->whereIn('type', [FleetUnitEventType::Pinned->value, FleetUnitEventType::Unpinned->value])
            ->where('note', "Booking #{$booking->getKey()}")
            ->where('id', '<', $issue->getKey())->orderByDesc('id')->first();

        return $last !== null && $last->type === FleetUnitEventType::Pinned;
    }

    /** The status the booking was issued from: `from_status` of its last event into `issued` (an extension is issued to issued). */
    private function statusBeforeIssue(RentalBooking $booking): BookingStatus
    {
        $event = RentalBookingEvent::query()->where('booking_id', $booking->getKey())
            ->where('to_status', BookingStatus::Issued->value)->where('from_status', '!=', BookingStatus::Issued->value)
            ->orderByDesc('id')->first();
        if ($event === null || $event->from_status === null) {
            throw IssueCancelRefused::noPreviousStatus();
        }

        return $event->from_status;
    }
}
