<?php

namespace App\Modules\Rental\Settings;

use App\Modules\Rental\Models\RentalSetting;
use Carbon\CarbonImmutable;

/**
 * P-404: the writing side of {@see ClosedDates}. The reader is untouched; this class only puts into
 * `rental_settings.blocked_dates` what the reader will take back as it is: a list of `Y-m-d`,
 * ascending, no repeats.
 *
 * The screen shows days as `d.m.Y` (the way the storefront prints them). What the reader returns is the
 * truth of what is closed, so the form is filled from it, and the journal compares the same thing.
 * An empty list is a legal state: no row, a row with `[]` and a row with null all read as no closed days.
 * Past dates are NOT removed on save: they stay until the manager takes them off, and the screen says so.
 */
final class ClosedDatesEditor
{
    /** @return list<string> `d.m.Y`, ascending: what the field shows */
    public static function forForm(): array
    {
        return array_map(fn (string $d): string => CarbonImmutable::createFromFormat('!Y-m-d', $d)->format('d.m.Y'), ClosedDates::all());
    }

    /** `Y-m-d` of one typed day (`d.m.Y`, `Y-m-d` or `d-m-Y`, the three the reader knows), or null when it is not a real day. */
    public static function parse(string $value): ?string
    {
        $value = trim($value);
        foreach (['!d.m.Y', '!Y-m-d', '!d-m-Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat($format, $value);
            } catch (\Throwable) {
                continue;
            }
            if ($date !== false && $date->format(ltrim($format, '!')) === $value) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $typed
     * @return list<string> `Y-m-d`, ascending, no repeats; unreadable items are dropped (the form refuses them before this)
     */
    public static function normalise(array $typed): array
    {
        $dates = [];
        foreach ($typed as $item) {
            $date = self::parse((string) $item);
            if ($date !== null) {
                $dates[$date] = true;
            }
        }
        ksort($dates);

        return array_map('strval', array_keys($dates));
    }

    /** Writes the list when it differs from what is read now; a row is created only when there is something to say. */
    public static function store(array $typed): void
    {
        $dates = self::normalise($typed);
        if ($dates === ClosedDates::all()) {
            return;
        }

        $row = RentalSetting::query()->first() ?? new RentalSetting;
        $row->blocked_dates = $dates;
        $row->save();
    }

    /**
     * How the journal says a list of closed days: dates as on the screen, an empty list in words.
     *
     * @param  list<string>  $dates  `Y-m-d`
     */
    public static function said(array $dates): string
    {
        if ($dates === []) {
            return 'закритих днів немає';
        }

        return implode(', ', array_map(fn (string $d): string => '«'.CarbonImmutable::createFromFormat('!Y-m-d', $d)->format('d.m.Y').'»', $dates));
    }
}
