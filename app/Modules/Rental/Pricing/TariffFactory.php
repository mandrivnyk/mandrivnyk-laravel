<?php

namespace App\Modules\Rental\Pricing;

use App\Modules\Rental\Enums\WeekendMode;
use App\Modules\Rental\Models\RentalSetting;
use App\Modules\Rental\Models\RentalTariff;

/**
 * Builds the {@see Tariff} value object from `rental_tariffs`,
 * `rental_tariff_tiers` and the single-row `rental_settings` (P-86).
 *
 * Mapping only, no arithmetic: the number is still `PriceCalculator`'s.
 * Arguments to `Tariff` are named on purpose (rental-schema.md, "Тариф"):
 * `tierCount` comes from the stored `tier_count`, never from the rows.
 *
 * The weekend flag follows `shopProkatProductPolicy::applyToSettings()`: a
 * tariff mode of `enabled`/`disabled` overrides the settings, `null` inherits.
 * With no `rental_settings` row the legacy defaults of
 * `shopProkatDatePolicy::defaults()` apply (Friday -> Monday, 2 billed days,
 * tier day 2), the same ones `Tariff` itself defaults to.
 */
final class TariffFactory
{
    /** @return array{enabled: bool, pickup_weekday: int, return_weekday: int, billed_days: int, tier_day: int} */
    public function weekendSettings(): array
    {
        $row = RentalSetting::query()->first();

        return [
            'enabled' => $row ? (bool) $row->weekend_enabled : true,
            'pickup_weekday' => $row ? (int) $row->weekend_pickup_weekday : 5,
            'return_weekday' => $row ? (int) $row->weekend_return_weekday : 1,
            'billed_days' => $row ? (int) $row->weekend_billed_days : 2,
            'tier_day' => $row ? (int) $row->weekend_tier_day : 2,
        ];
    }

    /** A product with no tariff row prices at zero, like a tariff with no range. */
    public function make(?RentalTariff $tariff): Tariff
    {
        $weekend = $this->weekendSettings();

        if ($tariff === null) {
            return new Tariff(
                [],
                tierCount: 0,
                weekendEnabled: $weekend['enabled'],
                weekendTierDay: $weekend['tier_day'],
                weekendBilledDays: $weekend['billed_days'],
            );
        }

        $enabled = match ($tariff->weekend_mode) {
            WeekendMode::Enabled => true,
            WeekendMode::Disabled => false,
            null => $weekend['enabled'],
        };

        return new Tariff(
            $tariff->tiers()->pluck('price', 'day')->all(),
            tierCount: (int) $tariff->tier_count,
            priceNext: (float) $tariff->price_next,
            weekendEnabled: $enabled,
            weekendTierDay: $weekend['tier_day'],
            weekendBilledDays: $weekend['billed_days'],
        );
    }
}
