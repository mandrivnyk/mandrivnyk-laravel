<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/architecture/rental-schema.md, "Парк" (ADR 0011): `fleet_units.status`.
 *
 * P-191: the words of a state live here and nowhere else. `label()` is the full word (a table cell, a
 * select, a tooltip), `short()` the abbreviation the occupancy board prints in a cell. Whoever shows a
 * state to a person reads these; the codes stay in the database. `Ready` has no short word: the board
 * paints nothing for a ready unit.
 */
enum FleetUnitStatus: string
{
    case Ready = 'ready';
    case Cleaning = 'cleaning';
    case Recompleting = 'recompleting';
    case Repair = 'repair';
    case WrittenOff = 'written_off';

    /** The full word of the state, as a person reads it. */
    public function label(): string
    {
        return match ($this) {
            self::Ready => 'готово',
            self::Cleaning => 'чистка',
            self::Recompleting => 'доукомплектація',
            self::Repair => 'ремонт',
            self::WrittenOff => 'списано',
        };
    }

    /** The board's cell word; null for `Ready`, which the board does not draw. */
    public function short(): ?string
    {
        return match ($this) {
            self::Ready => null,
            self::Cleaning => 'ЧИСТ',
            self::Recompleting => 'ДОУК',
            self::Repair => 'РЕМОНТ',
            self::WrittenOff => 'СПИС',
        };
    }

    /**
     * code => full word, in the order of the cases: what a select offers.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $s) => [$s->value => $s->label()])->all();
    }
}
