<?php

namespace App\Modules\Sites\Support;

use App\Modules\Rental\ShopTime;
use Carbon\CarbonImmutable;

/**
 * P-387: a period that has already begun to pass is moved to start today, keeping its length.
 *
 * This is production's `auto_correct_dates = 1` (legacy `shopProkatDatePolicy::normalize`, the
 * `past` branch): `from < today || to < today` becomes `from = earliest, to = from + the same
 * number of days`. The two bounds are one test, because a return before today has a pickup
 * before today as well (the request already guarantees `to >= from`).
 *
 * It lives at the edge where the dates are received - the calculator's address and the cart's
 * add - and NOT in the pricing ({@see \App\Modules\Rental\Pricing\RentalQuote}), which prices what it
 * is given. It is a calendar fact and says nothing about the park (ADR 0010). "Earliest" is today:
 * no lead time and no working days here (the card of P-387 leaves them out; production's
 * `minimum_lead_days` and `working_days` are another measurement). "Today" is the point's day
 * ({@see ShopTime}), not the server's UTC one.
 */
final class PastDates
{
    /**
     * @param  string  $from  Y-m-d, valid, not after `$to`
     * @param  string  $to  Y-m-d, valid
     * @return array{from: string, to: string, corrected: bool}
     */
    public static function fix(string $from, string $to): array
    {
        $today = ShopTime::today();

        if ($from >= $today->toDateString()) {
            return ['from' => $from, 'to' => $to, 'corrected' => false];
        }

        $days = (int) CarbonImmutable::createFromFormat('!Y-m-d', $from)->diffInDays(CarbonImmutable::createFromFormat('!Y-m-d', $to));

        return ['from' => $today->toDateString(), 'to' => $today->addDays($days)->toDateString(), 'corrected' => true];
    }
}
