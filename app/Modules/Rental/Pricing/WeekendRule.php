<?php

namespace App\Modules\Rental\Pricing;

/**
 * P-393: ONE value of the rule is a setting again - whether the promo is on for the shop
 * ({@see TariffFactory::weekendSettings()}, the `weekend_enabled` column of `rental_shop_settings`, a field on the settings
 * screen and a line in its journal). The constant {@see ENABLED} is its default for a table with
 * no row. The four other values stay constants: the owner never changed them.
 *
 * P-392: the weekend rule is a constant, not a setting. The owner decided on 2026-10-20 that it
 * has never changed, so it lives here, in one place, and nothing reads it from the database.
 *
 * Where the values come from: the live settings of the production shop, checked 2026-10-19..20 -
 * `weekend_enabled 1`, `weekend_pickup_day 5`, `weekend_return_day 1`, `weekend_price_days 2`.
 * The tier day (2) is the step whose price is the weekend rate (`price_2`, shopProkatPricing).
 *
 * `rental_settings` is NOT consulted: a row written there changes nothing, on purpose. Before
 * this card an empty table made these same numbers the fallback, so the right behaviour held by
 * coincidence; there is no fallback path any more, only this one source.
 */
final class WeekendRule
{
    /** Weekend pricing is on by default; a tariff may still switch it with its own `weekend_mode`. */
    public const ENABLED = true;

    /** Carbon day of week the weekend rental starts on: Friday. */
    public const PICKUP_WEEKDAY = 5;

    /** Carbon day of week it ends on: Monday. */
    public const RETURN_WEEKDAY = 1;

    /** Days billed for a weekend rental. */
    public const BILLED_DAYS = 2;

    /** The tariff step whose price is the weekend rate. */
    public const TIER_DAY = 2;
}
