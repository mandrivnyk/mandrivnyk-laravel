<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/architecture/rental-schema.md, "Бронювання" (ADR 0010): the strength
 * ladder `request -> verbal -> paid -> issued -> returned`, plus `cancelled`.
 * A stronger status only ever displaces a weaker one by a manager's
 * decision; the system never displaces it automatically. That rule is
 * business logic and belongs elsewhere — this enum only names the values.
 */
enum BookingStatus: string
{
    case Request = 'request';
    case Verbal = 'verbal';
    case Paid = 'paid';
    case Issued = 'issued';
    case Returned = 'returned';
    case Cancelled = 'cancelled';

    /**
     * P-574: is the manager still CHOOSING the thing to hand over? Said once, here, because a screen that asks
     * «what is free for these dates» is only useful before the issue: afterwards the thing is on the client's
     * hands (`Issued`), the rental is over (`Returned`), or the booking is gone (`Cancelled`), and a count of free
     * units under it is noise the manager has to read past.
     *
     * `match` without a default on purpose: a new status cannot slip in silently - whoever adds one answers this
     * question in the same move.
     */
    public function isBeforeIssuance(): bool
    {
        return match ($this) {
            self::Request, self::Verbal, self::Paid => true,
            self::Issued, self::Returned, self::Cancelled => false,
        };
    }
}
