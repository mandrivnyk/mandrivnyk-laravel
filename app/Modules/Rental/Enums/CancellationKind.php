<?php

namespace App\Modules\Rental\Enums;

/**
 * P-183: whose refusal the cancellation is. The free text of a cancellation says why in words and
 * no code can read it; this says which money rule applies, and a code can.
 *
 * `client`: the client backed out. The money is not returned (owner, 2026-10-09).
 * `force_majeure`: we could not issue what was booked. The client is offered other gear and, if he
 * declines, the money for the booking is returned (owner, 2026-10-09).
 *
 * Stored as `varchar(16)`, never a database enum (P-35): the list lives here. A booking cancelled
 * before P-183 has no kind (NULL) and no refund can be recorded against it: its kind is unknown.
 */
enum CancellationKind: string
{
    case Client = 'client';
    case ForceMajeure = 'force_majeure';

    /** The one money rule that depends on the kind: may a refund be recorded against this cancellation. */
    public function allowsRefund(): bool
    {
        return $this === self::ForceMajeure;
    }

    public function label(): string
    {
        return match ($this) {
            self::Client => 'Клієнт відмовився',
            self::ForceMajeure => 'Форсмажор: не змогли видати',
        };
    }
}
