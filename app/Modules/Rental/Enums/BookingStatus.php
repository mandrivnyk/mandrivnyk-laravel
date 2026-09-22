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
}
