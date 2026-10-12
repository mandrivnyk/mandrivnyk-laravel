<?php

namespace App\Modules\Rental;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;

/**
 * P-237: the clock of the rental point. Storage is UTC (`app.timezone`, which Laravel also writes timestamps with);
 * the point lives in `config('shop.timezone')`. Two things come from here and nowhere else:
 *
 * - "today" as a calendar date ({@see dateString()}, {@see today()}), the one definition every reader of "today" takes;
 * - a stored moment shown to a person ({@see local()}, {@see format()}).
 *
 * Booking dates (`date_from`, `date_to`) are calendar days, not moments, and are never passed through here.
 */
final class ShopTime
{
    public const DISPLAY = 'd.m.Y H:i';

    public static function zone(): string
    {
        return (string) config('shop.timezone');
    }

    /** The calendar date at the point right now, `Y-m-d`. */
    public static function dateString(): string
    {
        return CarbonImmutable::now(self::zone())->toDateString();
    }

    /** The point's calendar date of a stored moment, `Y-m-d`: what a row that says "the day it happened" must hold. */
    public static function dateOf(DateTimeInterface $moment): string
    {
        return self::local($moment)->toDateString();
    }

    /** The same date as midnight in the application zone, comparable with date-cast model attributes. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::dateString());
    }

    /** A stored moment (UTC) expressed in the point's zone, for display only. */
    public static function local(?DateTimeInterface $moment): ?CarbonImmutable
    {
        return $moment === null ? null : CarbonImmutable::instance($moment)->setTimezone(self::zone());
    }

    public static function format(?DateTimeInterface $moment, string $format = self::DISPLAY): ?string
    {
        return self::local($moment)?->format($format);
    }

    /** The point's calendar day `Y-m-d` as the [start, end] pair of moments in the application zone, for querying stored timestamps. */
    public static function dayBounds(string $from, string $to): array
    {
        $app = (string) config('app.timezone');

        return [
            CarbonImmutable::parse($from, self::zone())->startOfDay()->setTimezone($app),
            CarbonImmutable::parse($to, self::zone())->endOfDay()->setTimezone($app),
        ];
    }
}
