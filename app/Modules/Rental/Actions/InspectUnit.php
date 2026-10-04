<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-103 / ADR 0011: the inspection, done by a person. The unit gets one of the
 * five statuses and only `ready` puts it back into circulation. The inspection
 * also closes the occupancy of a **returned** booking (`actual_to` = now): that
 * is the moment the unit stops being held. An occupancy under a booking that is
 * still `issued` is left alone: the thing is not back.
 *
 * Inspecting always writes an event, even into the status the unit already has:
 * a second look after cleaning is an act too.
 */
final class InspectUnit
{
    public function __invoke(FleetUnit $unit, FleetUnitStatus $result, User $actor, ?string $note = null): FleetUnitEvent
    {
        if (! $unit->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Inspection needs a stored unit and actor.');
        }

        return DB::transaction(function () use ($unit, $result, $actor, $note): FleetUnitEvent {
            $current = FleetUnit::query()->lockForUpdate()->findOrFail($unit->getKey());
            $now = now();

            $event = FleetUnitEvent::create([
                'fleet_unit_id' => $current->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $current->current_location_id,
                'type' => FleetUnitEventType::Inspected,
                'occurred_at' => $now,
                'from_status' => $current->status,
                'to_status' => $result,
                'note' => $note,
            ]);

            Occupancy::query()
                ->where('fleet_unit_id', $current->getKey())
                ->where('cause', OccupancyCause::Booking->value)
                ->whereNull('actual_to')
                ->whereIn('booking_id', fn ($q) => $q->select('id')->from('rental_bookings')->where('status', BookingStatus::Returned->value))
                ->update(['actual_to' => $now]);

            $current->status = $result;
            $current->save();
            $unit->setRawAttributes($current->getAttributes(), true);

            return $event;
        });
    }
}
