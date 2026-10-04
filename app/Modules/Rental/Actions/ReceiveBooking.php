<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-103: the thing came back. The booking becomes `returned`; the units it held
 * get a `returned` event and **stay held**: their occupancy is left open and
 * their status is not touched. Only {@see InspectUnit} frees them (ADR 0011).
 *
 * A booking that is already `returned` writes nothing.
 *
 * @return list<FleetUnitEvent> one event per unit that was out under the booking
 */
final class ReceiveBooking
{
    public function __invoke(RentalBooking $booking, User $actor, ?string $note = null): array
    {
        if (! $booking->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Return needs a stored booking and actor.');
        }

        return DB::transaction(function () use ($booking, $actor, $note): array {
            $current = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());

            if ($current->status === BookingStatus::Returned) {
                $booking->setRawAttributes($current->getAttributes(), true);

                return [];
            }

            $now = now();
            $events = [];
            $held = Occupancy::query()->where('booking_id', $current->getKey())
                ->where('cause', OccupancyCause::Booking->value)
                ->whereNotNull('fleet_unit_id')->whereNotNull('actual_from')->whereNull('actual_to')->orderBy('id')->get();

            foreach ($held as $occupancy) {
                $unit = FleetUnit::query()->lockForUpdate()->findOrFail($occupancy->fleet_unit_id);
                $events[] = FleetUnitEvent::create([
                    'fleet_unit_id' => $unit->getKey(),
                    'actor_id' => $actor->getKey(),
                    'location_id' => $unit->current_location_id,
                    'type' => FleetUnitEventType::Returned,
                    'occurred_at' => $now,
                    'from_status' => $unit->status,
                    'to_status' => $unit->status,
                    'note' => $note,
                ]);
            }

            RentalBookingEvent::create([
                'booking_id' => $current->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $current->return_location_id,
                'from_status' => $current->status,
                'to_status' => BookingStatus::Returned,
                'occurred_at' => $now,
                'note' => $note,
            ]);
            $current->status = BookingStatus::Returned;
            $current->save();

            $booking->setRawAttributes($current->getAttributes(), true);

            return $events;
        });
    }
}
