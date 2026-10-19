<?php

namespace App\Modules\Rental;

use App\Modules\Rental\Models\RentalShopSetting;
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
     * P-369: a moment for a person who reads it on a screen or in a console: the point's clock and the zone's name, so the
     * reader does not have to guess which clock it is. Every place that shows "when it was loaded" takes this one spelling.
     */
    public static function stamp(?DateTimeInterface $moment, string $format = self::DISPLAY): ?string
    {
        return $moment === null ? null : self::format($moment, $format).' ('.self::zone().')';
    }

    /** P-285: the twelve months in the genitive, the case a date is said in ("20 серпня"). */
    private const MONTHS = [
        1 => 'січня', 2 => 'лютого', 3 => 'березня', 4 => 'квітня', 5 => 'травня', 6 => 'червня',
        7 => 'липня', 8 => 'серпня', 9 => 'вересня', 10 => 'жовтня', 11 => 'листопада', 12 => 'грудня',
    ];

    /**
     * P-281, P-285: a stretch of calendar days written for a person, the one spelling every screen takes, in the way the owner
     * chose ({@see RentalShopSetting::TERM_FORMATS}; `$format` overrides the setting, for an example on the settings screen).
     * Three rules hold in EVERY format: a single day is a single date; two different years say both dates in full; two different
     * months fold the year only, never the month. The default, `year_once`, is the spelling of P-281: `20.08 — 29.08.2026`.
     * `month_word_head` leaves the year off when `$yearInHeading` says the table's head already carries it
     * ({@see headingYear()}); without that, it writes the year like `month_word`. Booking dates are days, not moments, so nothing
     * is moved between zones. A missing end leaves the other alone.
     * Journal texts keep their own wording on purpose: changing it would part new events from the stored ones.
     */
    public static function span(DateTimeInterface|string|null $from, DateTimeInterface|string|null $to, ?string $format = null, bool $yearInHeading = false): string
    {
        $from = $from === null ? null : CarbonImmutable::parse($from);
        $to = $to === null ? null : CarbonImmutable::parse($to);
        $format ??= self::chosenFormat();
        $head = $yearInHeading && $format === RentalShopSetting::TERM_MONTH_WORD_HEAD;
        $words = in_array($format, [RentalShopSetting::TERM_MONTH_WORD, RentalShopSetting::TERM_MONTH_WORD_HEAD], true);

        if ($from === null || $to === null) {
            $one = $from ?? $to;

            return $one === null ? '' : self::date($one, $words, ! $head);
        }
        if ($from->toDateString() === $to->toDateString()) {
            return self::date($from, $words, ! $head);
        }

        $dash = $format === RentalShopSetting::TERM_YEAR_ONCE_DASH ? '-' : ' — ';

        if ($from->year !== $to->year || $format === RentalShopSetting::TERM_FULL) {
            return self::date($from, $words, true).$dash.self::date($to, $words, true);
        }
        if ($format === RentalShopSetting::TERM_MONTH_ONCE && $from->month === $to->month) {
            return $from->format('d').'-'.$to->format('d.m.Y');
        }
        if ($words) {
            $year = $head ? '' : ' '.$to->year;

            return $from->month === $to->month
                ? $from->day.'-'.$to->day.' '.self::MONTHS[$to->month].$year
                : $from->day.' '.self::MONTHS[$from->month].' — '.$to->day.' '.self::MONTHS[$to->month].$year;
        }

        return $from->format('d.m').$dash.$to->format('d.m.Y');
    }

    /**
     * P-285: the year a table's head may carry for `month_word_head`: the one year of EVERY date in it, else null. One row of
     * another year (or one row that itself crosses a year) and the head says nothing, so no cell is left without its year.
     * Null also when the chosen format does not put the year in the head.
     *
     * @param  iterable<array{0: DateTimeInterface|string|null, 1: DateTimeInterface|string|null}>  $pairs  [from, to] of each row
     */
    public static function headingYear(iterable $pairs, ?string $format = null): ?int
    {
        if (($format ?? self::chosenFormat()) !== RentalShopSetting::TERM_MONTH_WORD_HEAD) {
            return null;
        }
        $years = [];
        foreach ($pairs as [$from, $to]) {
            foreach ([$from, $to] as $day) {
                if ($day !== null) {
                    $years[CarbonImmutable::parse($day)->year] = true;
                }
            }
        }

        return count($years) === 1 ? array_key_first($years) : null;
    }

    /** The place of "(9 днів)": `under` (the second line) or `inline`. */
    public static function daysPlace(): string
    {
        $place = RentalShopSetting::current()->term_days_place;

        return $place === RentalShopSetting::DAYS_INLINE ? RentalShopSetting::DAYS_INLINE : RentalShopSetting::DAYS_UNDER;
    }

    /** The chosen spelling; a value outside the closed list reads as the default rather than as an empty cell. */
    private static function chosenFormat(): string
    {
        $format = (string) RentalShopSetting::current()->term_format;

        return in_array($format, RentalShopSetting::TERM_FORMATS, true) ? $format : RentalShopSetting::TERM_YEAR_ONCE;
    }

    private static function date(CarbonInterface $day, bool $words, bool $withYear): string
    {
        if (! $words) {
            return $day->format('d.m.Y');
        }

        return $day->day.' '.self::MONTHS[$day->month].($withYear ? ' '.$day->year : '');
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
