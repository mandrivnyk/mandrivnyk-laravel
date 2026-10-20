<?php

namespace App\Modules\Rental\Pricing;

use App\Modules\Rental\Enums\WeekendMode;
use App\Modules\Rental\Models\CurrentShopSetting;
use App\Modules\Rental\Models\RentalTariff;

/**
 * Builds the {@see Tariff} value object from `rental_tariffs`,
 * `rental_tariff_tiers` (P-86); the weekend rule is {@see WeekendRule} (P-392).
 *
 * Mapping only, no arithmetic: the number is still `PriceCalculator`'s.
 * Arguments to `Tariff` are named on purpose (rental-schema.md, "Тариф"):
 * `tierCount` comes from the stored `tier_count`, never from the rows.
 *
 * The weekend flag follows `shopProkatProductPolicy::applyToSettings()`: a
 * tariff mode of `enabled`/`disabled` overrides the settings, `null` inherits.
 * The settings are the constants of {@see WeekendRule} (Friday -> Monday, 2 billed
 * days, tier day 2) except `enabled` (P-393): the shop's switch, read from its settings row.
 */
final class TariffFactory
{
    /** @return array{enabled: bool, pickup_weekday: int, return_weekday: int, billed_days: int, tier_day: int} */
    public function weekendSettings(): array
    {
        return [
            'enabled' => app(CurrentShopSetting::class)->weekendEnabled(),
            'pickup_weekday' => WeekendRule::PICKUP_WEEKDAY,
            'return_weekday' => WeekendRule::RETURN_WEEKDAY,
            'billed_days' => WeekendRule::BILLED_DAYS,
            'tier_day' => WeekendRule::TIER_DAY,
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
