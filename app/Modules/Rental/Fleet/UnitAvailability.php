<?php

namespace App\Modules\Rental\Fleet;

use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Occupancy;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * P-103 / ADR 0011: which units of a model can be offered for a period.
 *
 * Free means `ready` and not held by an occupancy. A held unit is one with an
 * open occupancy (`actual_to` empty) that touches the period; an open occupancy
 * stays open after the return until the inspection closes it, so a returned but
 * not yet inspected unit is still held. An open occupancy whose planned end has
 * passed (overdue, or returned and waiting for inspection) is held for every
 * later period too: the thing is not on the shelf. Both ends are inclusive.
 *
 * P-195: an open row of another cause that has started (transit out, transit back, servicing) holds the unit for
 * every period at all: its end is an event somebody confirms, so no date can say it is over.
 *
 * P-219 / ADR 0012, items 5 and 6: counted per point. With a point named, only units whose current location is that
 * point count, and only when the point serves customers (`LocationRole::Customer`): a storage keeps things and issues
 * none, so naming one gives an empty list on purpose. With no point named the list is the one it was before the
 * point existed: every ready unit of the model, wherever it lies. Orders carry no point (all of them, migrated and
 * own, hold NULL there), so readers take the point from the booking, which always has `pickup_location_id`.
 *
 * This only looks. Issuing does not call it as a gate (ADR 0010).
 */
final class UnitAvailability
{
    /** @return Collection<int, FleetUnit> */
    public function freeFor(int $productId, CarbonInterface $from, CarbonInterface $to, ?int $locationId = null): Collection
    {
        return FleetUnit::query()
            ->where('catalogue_product_id', $productId)
            ->where('status', FleetUnitStatus::Ready->value)
            ->when($locationId !== null, fn ($q) => $q
                ->where('current_location_id', $locationId)
                ->whereExists(fn ($l) => $l->from('locations')->selectRaw('1')
                    ->whereColumn('locations.id', 'fleet_units.current_location_id')
                    ->where('locations.role', LocationRole::Customer->value)))
            ->whereNotExists(fn ($q) => $this->heldBy($q, $from, $to))
            ->orderBy('inventory_no')
            ->get();
    }

    /** Is this unit physically out, i.e. has an open occupancy of a booking (issued, or returned and not inspected). */
    public function isOut(FleetUnit $unit): bool
    {
        return Occupancy::query()
            ->where('fleet_unit_id', $unit->getKey())
            ->where('cause', OccupancyCause::Booking->value)
            ->whereNotNull('actual_from')
            ->whereNull('actual_to')
            ->exists();
    }

    private function heldBy($query, CarbonInterface $from, CarbonInterface $to)
    {
        return $query->from('occupancies')
            ->selectRaw('1')
            ->whereColumn('occupancies.fleet_unit_id', 'fleet_units.id')
            ->whereNull('occupancies.actual_to')
            ->where(fn ($q) => $q
                // P-195: a thing on the road or in servicing is held whatever the dates say: its end is an event, not a date.
                ->where(fn ($q) => $q->where('occupancies.cause', '!=', OccupancyCause::Booking->value)->whereNotNull('occupancies.actual_from'))
                ->orWhere(fn ($q) => $q
                    ->whereDate('occupancies.planned_from', '<=', $to->toDateString())
                    ->where(fn ($q) => $q
                        ->whereDate('occupancies.planned_to', '>=', $from->toDateString())
                        ->orWhere(fn ($q) => Overdue::constrain($q)))));
    }
}
