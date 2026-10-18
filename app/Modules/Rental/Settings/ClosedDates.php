<?php

namespace App\Modules\Rental\Settings;

use App\Modules\Rental\Models\RentalSetting;
use Carbon\CarbonImmutable;

/**
 * P-340: the dates the shop is closed on, the same for every product - legacy's `blocked_dates`
 * setting, read through `shopProkatDatePolicy::blockedDates()`: a list split on whitespace, comma
 * or semicolon, each item parsed as `d.m.Y`, `Y-m-d` or `d-m-Y`, the unreadable ones dropped,
 * sorted, no repeats.
 *
 * Global on purpose (ADR 0010: the storefront calendar shows only dates that are the same for
 * every product). Legacy also mixed a product's own booking dates into this list when its
 * `buffer_days` was above 0; that mixing is exactly the leak the ADR closes, and nothing here
 * takes a product. There is no `working_days` column in `rental_settings`, so weekdays are not
 * part of this answer.
 */
final class ClosedDates
{
    /** @return list<string> `Y-m-d`, ascending */
    public static function all(): array
    {
        $stored = RentalSetting::query()->first()?->blocked_dates ?? [];

        $dates = [];
        foreach ((array) $stored as $item) {
            foreach (preg_split('/[\s,;]+/u', trim((string) $item), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                $date = self::parse($token);
                if ($date !== null) {
                    $dates[$date] = true;
                }
            }
        }
        ksort($dates);

        return array_map('strval', array_keys($dates));
    }

    private static function parse(string $value): ?string
    {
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
}
