<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-195: a person confirms the thing arrived, and the open transit of the unit (out or back) closes
 * (`actual_to` = now). This is the only way a transit ends: no time limit, no estimate (ADR 0011 rule 4:
 * the end is an event). A unit on no road writes nothing and returns null.
 *
 * The booking is not touched: arrival at the client is not an issue, arrival at the shop is not the
 * return ({@see ReceiveBooking}) and not the inspection ({@see InspectUnit}).
 */
final class ConfirmArrival
{
    /** @return FleetUnitEvent|null the event written, null when the unit was on no road */
    public function __invoke(FleetUnit $unit, User $actor, ?string $note = null): ?FleetUnitEvent
    {
        if (! $unit->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Confirming an arrival needs a stored unit and actor.');
        }

        return DB::transaction(function () use ($unit, $actor, $note): ?FleetUnitEvent {
            $current = FleetUnit::query()->lockForUpdate()->findOrFail($unit->getKey());
            $rows = Occupancy::query()->where('fleet_unit_id', $current->getKey())
                ->whereIn('cause', array_map(fn (OccupancyCause $c) => $c->value, OccupancyCause::transit()))
                ->whereNull('actual_to')->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                return null;
            }

            $now = now();
            Occupancy::query()->whereKey($rows->pluck('id')->all())->update(['actual_to' => $now]);

            return FleetUnitEvent::create([
                'fleet_unit_id' => $current->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $current->current_location_id,
                'type' => FleetUnitEventType::Arrived,
                'occurred_at' => $now,
                'from_status' => $current->status,
                'to_status' => $current->status,
                'note' => $note ?? 'Booking #'.$rows->first()->booking_id,
            ]);
        });
    }
}
