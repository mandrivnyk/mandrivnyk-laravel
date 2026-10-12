<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\TransitRefused;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-195 / ADR 0012: the thing is handed to the post for the client. An open `transit_out` occupancy
 * holds the unit (nobody can be given it) and the client does not pay for it.
 *
 * No duration is guessed: `planned_from` and `planned_to` are both the day of dispatch (the columns
 * are NOT NULL) and nothing is read from them. The row stays open until {@see ConfirmArrival}; the
 * availability rule holds an open non-booking row whatever its dates say.
 *
 * Refused: a cancelled or returned booking, and a unit that is already on a road. A unit of another
 * model is a programming error, as in {@see IssueUnit}. The booking and the unit's status are not touched.
 */
final class DispatchUnit
{
    public function __invoke(RentalBooking $booking, FleetUnit $unit, User $actor, ?string $note = null): FleetUnitEvent
    {
        if (! $booking->exists || ! $unit->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Dispatch needs a stored booking, unit and actor.');
        }

        return DB::transaction(function () use ($booking, $unit, $actor, $note): FleetUnitEvent {
            $currentBooking = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());
            $currentUnit = FleetUnit::query()->lockForUpdate()->findOrFail($unit->getKey());

            if ($currentBooking->catalogue_product_id === null || $currentBooking->catalogue_product_id !== $currentUnit->catalogue_product_id) {
                throw new InvalidArgumentException('The unit is not of the booked model.');
            }
            if (in_array($currentBooking->status, [BookingStatus::Cancelled, BookingStatus::Returned], true)) {
                throw TransitRefused::bookingClosed($currentBooking->status->value);
            }
            $road = Occupancy::query()->where('fleet_unit_id', $currentUnit->getKey())
                ->whereIn('cause', array_map(fn (OccupancyCause $c) => $c->value, OccupancyCause::transit()))
                ->whereNull('actual_to')->first();
            if ($road !== null) {
                throw TransitRefused::alreadyOnTheRoad($currentUnit->inventory_no, $road->cause->value);
            }

            $now = now();
            Occupancy::create([
                'catalogue_product_id' => $currentUnit->catalogue_product_id,
                'fleet_unit_id' => $currentUnit->getKey(),
                'location_id' => $currentUnit->current_location_id,
                'cause' => OccupancyCause::TransitOut,
                'booking_id' => $currentBooking->getKey(),
                'planned_from' => \App\Modules\Rental\ShopTime::dateOf($now),
                'planned_to' => \App\Modules\Rental\ShopTime::dateOf($now),
                'actual_from' => $now,
            ]);

            $event = FleetUnitEvent::create([
                'fleet_unit_id' => $currentUnit->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $currentUnit->current_location_id,
                'type' => FleetUnitEventType::Dispatched,
                'occurred_at' => $now,
                'from_status' => $currentUnit->status,
                'to_status' => $currentUnit->status,
                'note' => $note ?? "Booking #{$currentBooking->getKey()}",
            ]);

            $unit->setRawAttributes($currentUnit->getAttributes(), true);

            return $event;
        });
    }
}
