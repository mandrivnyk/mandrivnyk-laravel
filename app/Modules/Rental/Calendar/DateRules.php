<?php

namespace App\Modules\Rental\Calendar;

use App\Modules\Rental\Pricing\WeekendRule;
use App\Modules\Rental\Settings\ClosedDates;

/**
 * P-454: the shop's rules for the dates of a rental, as a named list - the numbers of
 * `shopProkatDatePolicy::defaults()` as production holds them. The weekend part is not repeated
 * here: it is {@see WeekendRule} (Friday -> Monday, 2 billed days), and this class reads it from there.
 *
 * Where the values come from: the live settings of the production shop (`wa_app_settings`,
 * `app_id = shop.prokat`), measured 2026-10-24 and written on card P-454:
 *
 *   working_days [1,2,3,4,5]   weekend_enabled 1   weekend_pickup_day 5   weekend_return_day 1
 *   weekend_price_days 2       minimum_rental_days 1   minimum_lead_days 0   same_day_cutoff ''
 *   blocked_dates ''           maximum_advance_days 0  auto_correct_dates 1
 *
 * They are in code, not in a setting with a field on the admin screen, on purpose (the card does not touch
 * the admin); the owner never changed them. What is READ from this list: {@see WORKING_DAYS},
 * {@see AUTO_CORRECT}. What is NOT read, and why: `minimum_lead_days`, `same_day_cutoff` and
 * `maximum_advance_days` are 0 / empty, so the steps they drive (the earliest day moved by a lead time, the
 * horizon) are no-ops in production and are not ported; `minimum_rental_days` is 1, and a rental is always
 * billed at least 1 day, so its step never fires either. `blocked_dates` is empty in production and stays what
 * P-340 made it: a note on the page ({@see ClosedDates}), not a refusal.
 * If one of them ever becomes non-zero, the step has to be ported then, from `normalize()`.
 */
final class DateRules
{
    /** Carbon day of week: Monday..Friday. On the other two days the shop neither gives out nor takes back. */
    public const WORKING_DAYS = [1, 2, 3, 4, 5];

    /** Production's `auto_correct_dates = 1`: a date outside the rules is moved and the visitor is told; off, it is refused. */
    public const AUTO_CORRECT = true;

    /** The switch has no screen; tests (and a future setting) change it through `shop.auto_correct_dates`. */
    public static function autoCorrect(): bool
    {
        return (bool) config('shop.auto_correct_dates', self::AUTO_CORRECT);
    }
}
