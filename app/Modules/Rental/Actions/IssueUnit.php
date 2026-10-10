<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\UnitNotIssuable;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-103: a booking stops holding "one of N" and holds a concrete unit.
 *
 * One transaction: an occupancy row for the unit and the booking, an event of
 * the unit with the actor, the booking into `issued` with its own event. The
 * unit's own status is not touched: "out" is the open occupancy, not a status.
 *
 * The single refusal: a unit that is not `ready`, or is still out, is not
 * issued unless `$insistReason` says why. The reason goes into the event note
 * after the marker {@see self::INSIST_MARKER}. Nothing else is refused: a unit
 * already promised to another booking on those dates is shown, not forbidden
 * (ADR 0010). Quantity is not checked either.
 */
final class IssueUnit
{
    public const INSIST_MARKER = 'Наполягання: ';

    /** The note column is 255; the reason leaves room for the marker. */
    public const MAX_REASON = 200;

    public function __construct(private readonly UnitAvailability $availability) {}

    public function __invoke(RentalBooking $booking, FleetUnit $unit, User $actor, ?string $insistReason = null): FleetUnitEvent
    {
        if (! $booking->exists || ! $unit->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Issue needs a stored booking, unit and actor.');
        }

        return DB::transaction(function () use ($booking, $unit, $actor, $insistReason): FleetUnitEvent {
            $currentBooking = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());
            $currentUnit = FleetUnit::query()->lockForUpdate()->findOrFail($unit->getKey());

            if ($currentBooking->catalogue_product_id === null || $currentBooking->catalogue_product_id !== $currentUnit->catalogue_product_id) {
                throw new InvalidArgumentException('The unit is not of the booked model.');
            }

            // P-195: only the booking's own row says "issued"; a road of the same unit and booking (transit_out) does not.
            $open = Occupancy::query()->where('booking_id', $currentBooking->getKey())
                ->where('cause', OccupancyCause::Booking->value)
                ->where('fleet_unit_id', $currentUnit->getKey())->whereNotNull('actual_from')->whereNull('actual_to')->exists();
            if ($open) {
                throw new InvalidArgumentException('This unit is already issued under this booking.');
            }

            $note = $this->note($currentUnit, $insistReason);

            $now = now();
            // P-118: a unit pinned to this booking beforehand is issued on its own row, never on a second one.
            $pinned = Occupancy::query()->where('booking_id', $currentBooking->getKey())
                ->where('fleet_unit_id', $currentUnit->getKey())
                ->where('cause', OccupancyCause::Booking->value)
                ->whereNull('actual_from')->whereNull('actual_to')->orderBy('id')->lockForUpdate()->first();
            $row = [
                'catalogue_product_id' => $currentUnit->catalogue_product_id,
                'fleet_unit_id' => $currentUnit->getKey(),
                'location_id' => $currentUnit->current_location_id,
                'cause' => OccupancyCause::Booking,
                'booking_id' => $currentBooking->getKey(),
                'planned_from' => $currentBooking->date_from,
                'planned_to' => $currentBooking->date_to,
                'actual_from' => $now,
            ];
            if ($pinned !== null) {
                $pinned->update($row);
            } else {
                Occupancy::create($row);
            }

            $event = FleetUnitEvent::create([
                'fleet_unit_id' => $currentUnit->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $currentUnit->current_location_id,
                'type' => FleetUnitEventType::Issued,
                'occurred_at' => $now,
                'from_status' => $currentUnit->status,
                'to_status' => $currentUnit->status,
                'note' => $note,
            ]);

            if ($currentBooking->status !== BookingStatus::Issued) {
                RentalBookingEvent::create([
                    'booking_id' => $currentBooking->getKey(),
                    'actor_id' => $actor->getKey(),
                    'location_id' => $currentBooking->pickup_location_id,
                    'from_status' => $currentBooking->status,
                    'to_status' => BookingStatus::Issued,
                    'occurred_at' => $now,
                    'note' => null,
                ]);
                $currentBooking->status = BookingStatus::Issued;
                $currentBooking->save();
            }

            $booking->setRawAttributes($currentBooking->getAttributes(), true);
            $unit->setRawAttributes($currentUnit->getAttributes(), true);

            return $event;
        });
    }

    private function note(FleetUnit $unit, ?string $insistReason): ?string
    {
        $problems = [];
        if ($unit->status !== FleetUnitStatus::Ready) {
            $problems[] = "status {$unit->status->value}";
        }
        if ($this->availability->isOut($unit)) {
            $problems[] = 'still out';
        }

        $reason = $insistReason === null ? '' : trim($insistReason);

        if ($problems === []) {
            return $reason === '' ? null : $reason;
        }
        if ($reason === '') {
            throw $insistReason === null
                ? UnitNotIssuable::make($unit->inventory_no, implode(', ', $problems))
                : UnitNotIssuable::reasonMissing();
        }
        if (mb_strlen($reason) > self::MAX_REASON) {
            throw new InvalidArgumentException('The reason is longer than '.self::MAX_REASON.' characters.');
        }

        return self::INSIST_MARKER.$reason;
    }
}
