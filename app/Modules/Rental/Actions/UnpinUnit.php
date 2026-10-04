<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\UnitNotPinnable;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-118: takes back a pin made by {@see PinUnit}: the row is deleted and the unit is free again.
 *
 * Only a pin comes off, i.e. a row with an empty `actual_from`. A row with `actual_from` is an issued
 * unit; it goes back by {@see ReceiveBooking} and {@see InspectUnit}, and this refuses it.
 */
final class UnpinUnit
{
    public function __invoke(RentalBooking $booking, FleetUnit $unit, User $actor): FleetUnitEvent
    {
        if (! $booking->exists || ! $unit->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Unpinning needs a stored booking, unit and actor.');
        }

        return DB::transaction(function () use ($booking, $unit, $actor): FleetUnitEvent {
            $currentUnit = FleetUnit::query()->lockForUpdate()->findOrFail($unit->getKey());

            $rows = Occupancy::query()->where('booking_id', $booking->getKey())
                ->where('fleet_unit_id', $currentUnit->getKey())
                ->where('cause', OccupancyCause::Booking->value)->whereNull('actual_to')
                ->lockForUpdate()->get();

            if ($rows->contains(fn (Occupancy $o) => $o->actual_from !== null)) {
                throw UnitNotPinnable::alreadyIssued($currentUnit->inventory_no);
            }
            if ($rows->isEmpty()) {
                throw UnitNotPinnable::notPinned($currentUnit->inventory_no);
            }

            Occupancy::query()->whereKey($rows->pluck('id')->all())->delete();

            return FleetUnitEvent::create([
                'fleet_unit_id' => $currentUnit->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $currentUnit->current_location_id,
                'type' => FleetUnitEventType::Unpinned,
                'occurred_at' => now(),
                'from_status' => $currentUnit->status,
                'to_status' => $currentUnit->status,
                'note' => "Booking #{$booking->getKey()}",
            ]);
        });
    }
}
