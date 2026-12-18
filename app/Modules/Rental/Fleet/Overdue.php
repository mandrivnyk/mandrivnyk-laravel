<?php

namespace App\Modules\Rental\Fleet;

use App\Modules\Rental\ShopTime;
use Carbon\Carbon;

/**
 * P-214: the one definition of "overdue". An occupancy is overdue when it has started (`actual_from`), is not
 * closed (`actual_to` empty) and its `planned_to` is earlier than today. A fact derived from dates, never a state
 * in the database.
 *
 * Read by {@see UnitAvailability} (an overdue thing is held for every later period) and by the issuance screen
 * (the "overdue" filter and the words "прострочено на N днів"). Change it here and both move.
 */
final class Overdue
{
    /** Today as a date string, the one clock of the definition. */
    public static function today(): string
    {
        return ShopTime::dateString();
    }

    /** Constrain a query on the occupancies table (or its alias) to the overdue rows. */
    public static function constrain($query, string $table = 'occupancies')
    {
        return $query->whereNotNull("{$table}.actual_from")
            ->whereNull("{$table}.actual_to")
            ->whereDate("{$table}.planned_to", '<', self::today());
    }

    /** Whole days from the planned end to today; 0 for a date that is not before today. */
    public static function daysSince(mixed $plannedTo): int
    {
        $end = Carbon::parse($plannedTo)->startOfDay();
        $today = Carbon::parse(self::today())->startOfDay();

        return $end->lt($today) ? (int) $end->diffInDays($today) : 0;
    }

    /** "1 день", "3 дні", "5 днів", "11 днів", "21 день". */
    public static function daysWords(int $days): string
    {
        $last = $days % 10;
        $tens = $days % 100;
        $word = $tens >= 11 && $tens <= 14 ? __('днів') : match (true) {
            $last === 1 => __('день'),
            $last >= 2 && $last <= 4 => __('дні'),
            default => __('днів'),
        };

        return "{$days} {$word}";
    }
}
