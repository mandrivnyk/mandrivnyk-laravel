<?php

namespace App\Modules\Sites\Support;

use App\Modules\Rental\Calendar\DateRefused;
use App\Modules\Rental\Calendar\DateRules;
use App\Modules\Rental\Pricing\RentalQuote;
use App\Modules\Rental\Pricing\Tariff;
use App\Modules\Rental\Pricing\WeekendRule;
use App\Modules\Rental\ShopTime;
use Carbon\CarbonImmutable;

/**
 * P-454 (with P-387, whose past-dates step it contains): the dates a visitor may rent on - legacy's
 * `shopProkatDatePolicy::normalize()`, the rule and not the lines. The numbers are {@see DateRules} and {@see WeekendRule}.
 *
 * The steps, in legacy's order (the steps that need a lead time, a cut-off or a horizon are not here: those settings are 0 in production):
 *  1. a period that begins before today -> the earliest open day, the same length (`past`);
 *  2. a forbidden one-day weekend (Fri-Sat, Sat-Sun, Sun-Mon, or Sat/Sun alone) when the Friday is not already behind us ->
 *     from that Friday, to the Monday (`weekend_minimum`), only when the tariff has the weekend promo on;
 *  3. a pickup on a closed day -> the next open day, the same length (`schedule`);
 *  4. a return on a closed day -> the next open day (`schedule`).
 * Billed days are the weekend's 2 for a Friday -> Monday, else the calendar days (at least 1).
 *
 * `$autoCorrect` off ({@see DateRules::autoCorrect()}): the first rule broken is a {@see DateRefused}, nothing is moved.
 *
 * It sits at the edge that receives the dates (the calculator's address and the cart's add) and NOT in the pricing
 * ({@see RentalQuote}), which prices what it is given and never judges a date. It says nothing about
 * the park (ADR 0010). "Today" is the point's day ({@see ShopTime}).
 */
final class RentalDates
{
    /**
     * @param  string  $from  Y-m-d, valid, not after `$to`
     * @param  string  $to  Y-m-d, valid
     * @param  bool  $weekendEnabled  the tariff's own answer ({@see Tariff::isWeekendEnabled()})
     * @return array{from: string, to: string, corrected: bool, reason: ?string}
     *
     * @throws DateRefused
     */
    public static function normalize(string $from, string $to, bool $weekendEnabled = true, ?bool $autoCorrect = null): array
    {
        $autoCorrect ??= DateRules::autoCorrect();
        $today = ShopTime::today();
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $from);
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $to);
        $length = self::days($from, $to); // legacy's `$duration`: taken once, from what was sent
        $reason = null;

        $earliest = self::nextOpenDay($today);

        if ($from < $today) {
            self::need($autoCorrect, 'past_rejected');
            $from = $earliest;
            $to = $from->addDays($length);
            $reason = 'past';
        }

        $weekendStart = $from->subDays(($from->dayOfWeek - WeekendRule::PICKUP_WEEKDAY + 7) % 7);
        if ($weekendEnabled && self::isForbiddenOneDayWeekend($from, $to) && $weekendStart >= $earliest) {
            self::need($autoCorrect, 'weekend_rejected');
            $from = $weekendStart;
            $to = $from->addDays(self::weekendSpan());
            $reason = 'weekend_minimum';
        }

        if (! self::isOpenDay($from)) {
            self::need($autoCorrect, 'schedule_rejected');
            $from = self::nextOpenDay($from);
            $to = $from->addDays($length);
            $reason = 'schedule';
        }
        if (! self::isOpenDay($to)) {
            self::need($autoCorrect, 'schedule_rejected');
            $to = self::nextOpenDay($to);
            $reason ??= 'schedule';
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'corrected' => $reason !== null, 'reason' => $reason];
    }

    /**
     * P-455: the earliest day a visitor can pick up on - today when the shop is open today, else the next open day. The same
     * `$earliest` that {@see normalize()} moves a past period to, so a field filled with it is never corrected.
     */
    public static function earliest(): string
    {
        return self::nextOpenDay(ShopTime::today())->toDateString();
    }

    /** The key under `sites.calculator.*` of the sentence that tells the visitor why the dates were moved. */
    public static function noticeKey(string $reason): string
    {
        return match ($reason) {
            'weekend_minimum' => 'weekend_corrected',
            'schedule' => 'schedule_corrected',
            default => 'past_corrected',
        };
    }

    private static function need(bool $autoCorrect, string $refusal): void
    {
        if (! $autoCorrect) {
            throw new DateRefused($refusal);
        }
    }

    private static function days(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) abs($from->diffInDays($to));
    }

    private static function isOpenDay(CarbonImmutable $day): bool
    {
        return in_array($day->dayOfWeek, DateRules::WORKING_DAYS, true);
    }

    private static function nextOpenDay(CarbonImmutable $day): CarbonImmutable
    {
        while (! self::isOpenDay($day)) {
            $day = $day->addDay();
        }

        return $day;
    }

    /** Days from the pickup weekday to the return weekday: Friday -> Monday is 3. */
    private static function weekendSpan(): int
    {
        return (WeekendRule::RETURN_WEEKDAY - WeekendRule::PICKUP_WEEKDAY + 7) % 7 ?: 7;
    }

    /** One day over Fri-Sat, Sat-Sun or Sun-Mon, or no day at all on a Saturday or a Sunday: the weekend cannot be taken in pieces. */
    private static function isForbiddenOneDayWeekend(CarbonImmutable $from, CarbonImmutable $to): bool
    {
        $days = self::days($from, $to);
        $pair = [$from->dayOfWeek, $to->dayOfWeek];

        return ($days === 1 && in_array($pair, [[5, 6], [6, 0], [0, 1]], true))
            || ($days === 0 && in_array($from->dayOfWeek, [0, 6], true));
    }
}
