<?php

namespace App\Modules\Rental\Journal;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use Illuminate\Support\Str;

/**
 * P-551: the journal of a unit learns about edits of its card. One edit is one event that names ALL the fields
 * changed, as the supplier journal does (P-523). `status` is not among the fields: its change is the business of
 * TransitionUnit and has its own event, so this class is called by the form's save, never by a model hook (a hook would
 * make every action write two events).
 *
 * The note of an event is 255 characters, and the writer is strict: a value that does not fit makes the insert fail,
 * not shorten. So the sentence is built with values cut to a length that fits, and when even the shortest cut does not
 * fit it keeps the NAMES only. The name of a changed field is therefore never lost; a value may be cut, never invented.
 */
final class FleetUnitEditJournal
{
    /** Fields in the order of the owner's card. */
    public const FIELDS = [
        'catalogue_product_variant_id' => 'варіант',
        'inventory_no' => 'інвентарний номер',
        'current_location_id' => 'розташування',
        'acquired_at' => 'дата придбання',
        'condition_note' => 'примітка про стан',
    ];

    private const NOTE_LIMIT = 255;

    /**
     * @param  array<string, mixed>  $before  the watched fields as they were: raw attribute values
     * @return FleetUnitEvent|null null when nothing watched changed
     */
    public static function record(FleetUnit $unit, array $before, ?User $actor): ?FleetUnitEvent
    {
        $changed = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $was = $before[$field] ?? null;
            $now = $unit->getRawOriginal($field);
            if (self::normal($field, $was) !== self::normal($field, $now)) {
                $changed[$field] = [$was, $now];
            }
        }
        if ($changed === []) {
            return null;
        }

        return FleetUnitEvent::create([
            'fleet_unit_id' => $unit->id,
            'actor_id' => $actor?->id,
            'location_id' => $unit->current_location_id,
            'type' => FleetUnitEventType::Edited,
            'occurred_at' => now(),
            'from_status' => null,
            'to_status' => $unit->status,
            'note' => self::sentence($unit, $changed),
        ]);
    }

    /** @return array<string, mixed> */
    public static function snapshot(FleetUnit $unit): array
    {
        $out = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $out[$field] = $unit->getRawOriginal($field);
        }

        return $out;
    }

    private static function normal(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($field === 'acquired_at') {
            return substr((string) $value, 0, 10);
        }

        return (string) $value;
    }

    /** @param  array<string, array{0: mixed, 1: mixed}>  $changed */
    private static function sentence(FleetUnit $unit, array $changed): string
    {
        $shown = [];
        foreach ($changed as $field => [$was, $now]) {
            $shown[$field] = [self::show($unit, $field, $was), self::show($unit, $field, $now)];
        }

        foreach ([60, 40, 24, 12, 6] as $cut) {
            $parts = [];
            foreach ($shown as $field => [$was, $now]) {
                $parts[] = self::FIELDS[$field].': '.Str::limit($was, $cut, '…').' → '.Str::limit($now, $cut, '…');
            }
            $text = 'Змінено — '.implode('; ', $parts);
            if (mb_strlen($text) <= self::NOTE_LIMIT) {
                return $text;
            }
        }

        // Names only: five names at most, far inside the limit.
        return 'Змінено — '.implode(', ', array_map(fn (string $f): string => self::FIELDS[$f], array_keys($changed)));
    }

    private static function show(FleetUnit $unit, string $field, mixed $value): string
    {
        $value = self::normal($field, $value);

        return match ($field) {
            'catalogue_product_variant_id' => $value === null ? 'не названо' : '«'.self::variantName($unit, (int) $value).'»',
            'current_location_id' => '«'.(Location::query()->whereKey((int) $value)->value('name') ?? '№ '.$value).'»',
            'acquired_at' => $value === null ? 'невідомо' : date('d.m.Y', strtotime($value)),
            default => $value === null ? 'порожньо' : '«'.$value.'»',
        };
    }

    private static function variantName(FleetUnit $unit, int $id): string
    {
        $variant = CatalogueProductVariant::query()->with('translations')->find($id);
        if ($variant === null) {
            return '№ '.$id;
        }

        return FleetUnitResource::labelsFor(collect([$variant]))[$id] ?? '№ '.$id;
    }
}
