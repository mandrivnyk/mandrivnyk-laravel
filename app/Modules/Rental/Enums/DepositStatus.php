<?php

namespace App\Modules\Rental\Enums;

/**
 * docs/architecture/rental-schema.md, "Застава: життєвий цикл" (ADR 0015).
 * A status is the manager's claim, recorded with an actor and a time; the
 * system never learns about a refund on its own. This enum only names the
 * values.
 */
enum DepositStatus: string
{
    case Expected = 'expected';
    case Held = 'held';
    case Returned = 'returned';
    case PartiallyReturned = 'partially_returned';
    case Withheld = 'withheld';
}
