<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\UnitNotPinnable;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-118 / ADR 0011: the manager may set a concrete unit aside for a booking before issue.
 *
 * A pin is an `occupancies` row with the booking's planned dates and an empty `actual_from`: set
 * aside, not issued. There is no new column and nothing on `rental_bookings`. Whether the unit is
 * taken is read by {@see UnitAvailability::freeFor()} as it always was: an open row that touches the
 * dates holds the unit, issued or not. {@see IssueUnit} then takes this very row instead of creating
 * a second one.
 *
 * Refused: a booking that is cancelled or returned, a model without per-unit tracking, a unit of
 * another model, and a unit that is not free for the booking's dates (not ready, or held by another
 * booking). Pinning the same unit to the same booking twice writes nothing and returns null. The
 * unit's status is not touched. The event of the unit carries the actor.
 */
final class PinUnit
{
    public function __construct(private readonly UnitAvailability $availability) {}

    /** @return FleetUnitEvent|null the event written, null when the unit was already pinned to this booking */
    public function __invoke(RentalBooking $booking, FleetUnit $unit, User $actor): ?FleetUnitEvent
    {
        if (! $booking->exists || ! $unit->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Pinning needs a stored booking, unit and actor.');
        }

        return DB::transaction(function () use ($booking, $unit, $actor): ?FleetUnitEvent {
            $currentBooking = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());
            $currentUnit = FleetUnit::query()->lockForUpdate()->findOrFail($unit->getKey());

            if ($currentBooking->catalogue_product_id === null || $currentBooking->catalogue_product_id !== $currentUnit->catalogue_product_id) {
                throw new InvalidArgumentException('The unit is not of the booked model.');
            }
            $product = CatalogueProduct::query()->findOrFail($currentBooking->catalogue_product_id);
            if (! $product->tracks_units) {
                throw UnitNotPinnable::notTracked($product->slug);
            }
            if (in_array($currentBooking->status, [BookingStatus::Cancelled, BookingStatus::Returned], true)) {
                throw UnitNotPinnable::bookingClosed($currentBooking->status->value);
            }

            $mine = Occupancy::query()->where('booking_id', $currentBooking->getKey())
                ->where('fleet_unit_id', $currentUnit->getKey())
                ->where('cause', OccupancyCause::Booking->value)->whereNull('actual_to')->exists();
            if ($mine) {
                return null;
            }

            $free = $this->availability->freeFor($currentUnit->catalogue_product_id, $currentBooking->date_from, $currentBooking->date_to, $currentBooking->pickup_location_id);
            if (! $free->contains('id', $currentUnit->getKey())) {
                throw UnitNotPinnable::notFree($currentUnit->inventory_no);
            }

            Occupancy::create([
                'catalogue_product_id' => $currentUnit->catalogue_product_id,
                'fleet_unit_id' => $currentUnit->getKey(),
                'location_id' => $currentUnit->current_location_id,
                'cause' => OccupancyCause::Booking,
                'booking_id' => $currentBooking->getKey(),
                'planned_from' => $currentBooking->date_from,
                'planned_to' => $currentBooking->date_to,
                'actual_from' => null,
            ]);

            return FleetUnitEvent::create([
                'fleet_unit_id' => $currentUnit->getKey(),
                'actor_id' => $actor->getKey(),
                'location_id' => $currentUnit->current_location_id,
                'type' => FleetUnitEventType::Pinned,
                'occurred_at' => now(),
                'from_status' => $currentUnit->status,
                'to_status' => $currentUnit->status,
                'note' => "Booking #{$currentBooking->getKey()}",
            ]);
        });
    }
}
