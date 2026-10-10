<?php

namespace App\Modules\Rental\Exceptions;

use RuntimeException;

/**
 * P-195: the refusals of the transit acts. Few on purpose (ADR 0010): a cancelled booking sends nothing,
 * and one unit is on one road at a time.
 */
final class TransitRefused extends RuntimeException
{
    public static function bookingClosed(string $status): self
    {
        return new self("A booking in status {$status} sends nothing by post.");
    }

    public static function alreadyOnTheRoad(string $inventoryNo, string $cause): self
    {
        return new self("Unit {$inventoryNo} is already on the road ({$cause}): confirm its arrival first.");
    }
}
