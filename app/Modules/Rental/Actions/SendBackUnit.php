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
 * P-195 / ADR 0011 rule 9: the client handed the thing to the post on the way back. An open `transit_back`
 * occupancy holds the unit from that moment until {@see ConfirmArrival}. It is not the return: the booking
 * becomes `returned` by {@see ReceiveBooking} and the unit is freed by {@see InspectUnit}, as before.
 *
 * Refused: a cancelled booking, and a unit still on a road (the outbound arrival is confirmed first;
 * the system does not guess that it arrived). Same shape and dates as {@see DispatchUnit}.
 */
final class SendBackUnit
{
    public function __invoke(RentalBooking $booking, FleetUnit $unit, User $actor, ?string $note = null): FleetUnitEvent
    {
        if (! $booking->exists || ! $unit->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Sending back needs a stored booking, unit and actor.');
        }

        return DB::transaction(function () use ($booking, $unit, $actor, $note): FleetUnitEvent {
            $currentBooking = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());
            $currentUnit = FleetUnit::query()->lockForUpdate()->findOrFail($unit->getKey());

            if ($currentBooking->catalogue_product_id === null || $currentBooking->catalogue_product_id !== $currentUnit->catalogue_product_id) {
                throw new InvalidArgumentException('The unit is not of the booked model.');
            }
            if ($currentBooking->status === BookingStatus::Cancelled) {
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
                'cause' => OccupancyCause::TransitBack,
                'booking_id' => $currentBooking->getKey(),
                'planned_from' => \App\Modules\Rental\ShopTime::dateOf($now),
                'planned_to' => \App\Modules\Rental\ShopTime::dateOf($now),
                'actual_from' => $now,
            ]);

            $event = FleetUnitEvent::create([
                'fleet_unit_id' => $currentUnit->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $currentUnit->current_location_id,
                'type' => FleetUnitEventType::SentBack,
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
