<?php

namespace App\Modules\Rental\Exceptions;

use RuntimeException;

/**
 * P-176: the refusals of extending a rental.
 */
final class BookingNotExtendable extends RuntimeException
{
    public static function reasonMissing(): self
    {
        return new self('An extension needs a reason in words.');
    }

    public static function reasonTooLong(int $max): self
    {
        return new self("The reason is longer than {$max} characters.");
    }

    public static function notOut(string $status): self
    {
        return new self("A booking in status {$status} is not extended: only a rental that is out is. Before the issue the dates are corrected on the order, and a returned one is history.");
    }

    public static function notLater(string $current, string $asked): self
    {
        return new self("The new end {$asked} is not after the current {$current}. Coming back earlier is a return, not a negative extension.");
    }

    public static function noModel(): self
    {
        return new self('A booking without a model cannot be priced again.');
    }

    public static function notPriced(): self
    {
        return new self('The model has no tariff for these dates, so the new sum cannot be counted.');
    }
}
