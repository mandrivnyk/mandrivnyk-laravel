<?php

namespace App\Modules\Rental\Journal;

use App\Access\Journal\JournalEntry;
use App\Access\Journal\JournalSource;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Models\FleetUnitEvent;

/** P-280: the journal of the fleet (P-103) for the screen of journals; the sentence is the unit journal's columns joined. */
final class FleetUnitEventsSource implements JournalSource
{
    public const NO_ACTOR = 'без актора';

    public function key(): string
    {
        return 'fleet';
    }

    public function tab(): string
    {
        return __('Парк');
    }

    public function model(): string
    {
        return FleetUnitEvent::class;
    }

    public function importedCondition(): ?string
    {
        return null;
    }

    public function kindColumn(): ?string
    {
        return 'type';
    }

    public function kinds(): array
    {
        $kinds = [];
        foreach (FleetUnitEventType::cases() as $type) {
            $kinds[$type->value] = $type->label();
        }

        return $kinds;
    }

    public function searchColumns(): array
    {
        return ['note'];
    }

    public function entries(array $ids): array
    {
        $out = [];
        foreach (FleetUnitEvent::query()->with(['actor', 'fleetUnit:id,inventory_no'])->whereKey($ids)->get() as $event) {
            // P-551: an edit changes no state, so the arrow of states would be a lie; its note says what changed.
            $text = $event->type === FleetUnitEventType::Edited
                ? $event->type->label()
                : $event->type->label().': '.($event->from_status?->label() ?? '—').' → '.$event->to_status->label();
            if ($event->note !== null && $event->note !== '') {
                $text .= ' — '.$event->note;
            }

            $out[$event->id] = new JournalEntry(
                $this->key(), $event->id, $event->occurred_at,
                $event->actor?->name ?? self::NO_ACTOR, $event->actor !== null,
                $event->fleetUnit === null ? __('Одиниця вже видалена') : __('Одиниця :no', ['no' => $event->fleetUnit->inventory_no]),
                $event->fleetUnit === null ? null : FleetUnitResource::getUrl('edit', ['record' => $event->fleetUnit->id]),
                $text, $event->type->label(),
            );
        }

        return $out;
    }
}
