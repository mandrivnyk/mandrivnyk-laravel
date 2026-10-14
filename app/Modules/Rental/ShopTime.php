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

    /**
     * P-281: a stretch of calendar days written for a person, the one spelling every screen takes. The year is said once when both
     * ends fall in it (`20.08 — 29.08.2026`), twice when they do not (`29.12.2025 — 03.01.2026`), and a single day is a single date
     * (`02.09.2026`). Booking dates are days, not moments, so nothing is moved between zones. A missing end leaves the other alone.
     * Journal texts keep their own wording on purpose: changing it would part new events from the stored ones.
     */
    public static function span(DateTimeInterface|string|null $from, DateTimeInterface|string|null $to): string
    {
        $from = $from === null ? null : CarbonImmutable::parse($from);
        $to = $to === null ? null : CarbonImmutable::parse($to);

        if ($from === null || $to === null) {
            return ($from ?? $to)?->format('d.m.Y') ?? '';
        }
        if ($from->toDateString() === $to->toDateString()) {
            return $from->format('d.m.Y');
        }

        return $from->year === $to->year
            ? $from->format('d.m').' — '.$to->format('d.m.Y')
            : $from->format('d.m.Y').' — '.$to->format('d.m.Y');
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
