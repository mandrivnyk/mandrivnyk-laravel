<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Exceptions\UnitNotWrittenOff;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-190 / ADR 0013: a written-off unit comes back into the park. A correction, not one more
 * transition: the reason is required and stored as the event's note, the event type is
 * `reinstated`, the actor is a person.
 *
 * The unit does not go to `ready`: a thing that was counted lost does not enter circulation
 * without a look. It lands in {@see self::RETURNS_TO} and leaves it by {@see InspectUnit}, like any
 * other unit. The choice of that status is the card's proposal ("a status that demands an
 * inspection"); the code has no dedicated "awaiting inspection" status, and adding one would be
 * a change of ADR 0011, so it is named to the owner in the report.
 *
 * It goes through {@see TransitionUnit::record()}: there is still one path that writes a status.
 */
final class ReinstateUnit
{
    public const RETURNS_TO = FleetUnitStatus::Recompleting;

    public function __construct(private readonly TransitionUnit $transition) {}

    public function __invoke(FleetUnit $unit, User $actor, string $reason): FleetUnitEvent
    {
        $reason = trim($reason);
        if (! $unit->exists || ! $actor->exists || $reason === '') {
            throw new InvalidArgumentException('A reinstatement needs a stored unit, a stored actor and a reason.');
        }

        return DB::transaction(function () use ($unit, $actor, $reason): FleetUnitEvent {
            $current = FleetUnit::query()->lockForUpdate()->findOrFail($unit->getKey());

            if ($current->status !== FleetUnitStatus::WrittenOff) {
                throw UnitNotWrittenOff::make($current->inventory_no);
            }

            $event = $this->transition->record($current, self::RETURNS_TO, $actor, FleetUnitEventType::Reinstated, $reason);
            $unit->setRawAttributes($current->getAttributes(), true);

            return $event;
        });
    }
}
