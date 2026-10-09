<?php

namespace App\Modules\Rental\Exceptions;

use RuntimeException;

/**
 * P-169: the refusals of cancelling a booking.
 */
final class BookingNotCancellable extends RuntimeException
{
    public static function reasonMissing(): self
    {
        return new self('A cancellation needs a reason in words.');
    }

    public static function reasonTooLong(int $max): self
    {
        return new self("The reason is longer than {$max} characters.");
    }

    public static function notWithdrawable(string $status): self
    {
        return new self("A booking in status {$status} is not cancelled: once issued it comes back by a return, and a returned one is history.");
    }
}
