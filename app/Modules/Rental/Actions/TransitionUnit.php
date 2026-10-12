<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\UnitWrittenOff;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Occupancy;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * M-13 / ADR 0013: the only way a unit changes status, the same shape as
 * {@see TransitionOrder} (P-83).
 *
 * One operation, one transaction: the event and `fleet_units.status` are written
 * together, or neither. Any status into any status (no matrix); what the system
 * keeps is that every step is an event with a person, a time and a transition.
 *
 *  - the actor is a persisted `User`, never null;
 *  - `from_status` is read from the row under `FOR UPDATE`;
 *  - a transition into the status the unit already has writes nothing;
 *  - a written-off unit does not change status at all, except by a {@see FleetUnitEventType::Reinstated}
 *    event (P-190, {@see ReinstateUnit}); every other path is refused with {@see UnitWrittenOff}.
 *
 * {@see InspectUnit} goes the same way through {@see self::record()}: there is no second path.
 * P-195: the same path keeps the unit's `servicing` occupancy. Entering cleaning, recompleting or repair opens one
 * (if none is open; moving between those three keeps the one row), leaving them for `ready` or `written_off`
 * closes it. It is written for tracked units only because only they have a status; a counted model has nothing to
 * enter and nothing to leave, so its servicing is not recorded at all (see the P-195 report).
 *
 * FleetUnit's `updating` hook refuses a dirty `status` unless {@see self::isOpenFor()} says this
 * class opened the window for that very unit.
 */
final class TransitionUnit
{
    /** @var array<int, true> unit ids whose status this class is writing right now */
    private static array $open = [];

    /** @return FleetUnitEvent|null the event written, null when the unit was already in `$to` */
    public function __invoke(FleetUnit $unit, FleetUnitStatus $to, User $actor, ?string $note = null): ?FleetUnitEvent
    {
        if (! $unit->exists || ! $actor->exists) {
            throw new InvalidArgumentException('A status change needs a stored unit and actor.');
        }

        return DB::transaction(function () use ($unit, $to, $actor, $note): ?FleetUnitEvent {
            $current = FleetUnit::query()->lockForUpdate()->findOrFail($unit->getKey());

            if ($current->status === $to) {
                $unit->setRawAttributes($current->getAttributes(), true);

                return null;
            }

            $event = $this->record($current, $to, $actor, FleetUnitEventType::StatusChanged, $note);
            $unit->setRawAttributes($current->getAttributes(), true);

            return $event;
        });
    }

    /**
     * Writes the event and the status of a unit that the caller has already locked inside its own
     * transaction. Always writes, even into the same status: callers decide whether that is an act.
     */
    public function record(FleetUnit $locked, FleetUnitStatus $to, User $actor, FleetUnitEventType $type, ?string $note = null, mixed $now = null): FleetUnitEvent
    {
        if (! $actor->exists) {
            throw new InvalidArgumentException('A status change needs a stored actor.');
        }
        if ($type === FleetUnitEventType::Reinstated) {
            // P-190: the one door out of the write-off, and only out of it, and never back into it.
            if ($locked->status !== FleetUnitStatus::WrittenOff || $to === FleetUnitStatus::WrittenOff) {
                throw new InvalidArgumentException('A reinstatement takes a written-off unit into a status other than written off.');
            }
        } elseif ($locked->status === FleetUnitStatus::WrittenOff) {
            throw UnitWrittenOff::make($locked->inventory_no);
        }

        $event = FleetUnitEvent::create([
            'fleet_unit_id' => $locked->getKey(),
            'actor_id' => $actor->getKey(),
            'location_id' => $locked->current_location_id,
            'type' => $type,
            'occurred_at' => $now ?? now(),
            'from_status' => $locked->status,
            'to_status' => $to,
            'note' => $note,
        ]);

        self::through($locked->getKey(), function () use ($locked, $to): void {
            $locked->status = $to;
            $locked->save();
        });
        $this->keepServicing($locked, $to, $event->occurred_at);

        return $event;
    }

    private function keepServicing(FleetUnit $unit, FleetUnitStatus $to, mixed $at): void
    {
        $open = Occupancy::query()->where('fleet_unit_id', $unit->getKey())
            ->where('cause', OccupancyCause::Servicing->value)->whereNull('actual_to');

        if (in_array($to, [FleetUnitStatus::Cleaning, FleetUnitStatus::Recompleting, FleetUnitStatus::Repair], true)) {
            if (! (clone $open)->exists()) {
                Occupancy::create([
                    'catalogue_product_id' => $unit->catalogue_product_id,
                    'fleet_unit_id' => $unit->getKey(),
                    'location_id' => $unit->current_location_id,
                    'cause' => OccupancyCause::Servicing,
                    'booking_id' => null,
                    'planned_from' => \App\Modules\Rental\ShopTime::dateOf($at),
                    'planned_to' => \App\Modules\Rental\ShopTime::dateOf($at),
                    'actual_from' => $at,
                ]);
            }

            return;
        }

        $open->update(['actual_to' => $at]);
    }

    public static function isOpenFor(FleetUnit $unit): bool
    {
        return isset(self::$open[$unit->getKey()]);
    }

    private static function through(int|string $unitId, Closure $write): void
    {
        self::$open[$unitId] = true;
        try {
            $write();
        } finally {
            unset(self::$open[$unitId]);
        }
    }
}
