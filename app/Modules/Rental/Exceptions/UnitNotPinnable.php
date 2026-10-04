<?php

namespace App\Modules\Rental\Exceptions;

use RuntimeException;

/**
 * P-118: the refusals of pinning a unit to a booking before issue, and of unpinning it.
 */
final class UnitNotPinnable extends RuntimeException
{
    public static function notTracked(string $slug): self
    {
        return new self("Model {$slug} is not tracked per unit: it has no units to pin.");
    }

    public static function bookingClosed(string $status): self
    {
        return new self("A booking in status {$status} does not take a unit.");
    }

    public static function notFree(string $inventoryNo): self
    {
        return new self("Unit {$inventoryNo} is not ready or is held by another booking on these dates.");
    }

    public static function alreadyIssued(string $inventoryNo): self
    {
        return new self("Unit {$inventoryNo} is already issued under this booking: it is returned by a return, not unpinned.");
    }

    public static function notPinned(string $inventoryNo): self
    {
        return new self("Unit {$inventoryNo} is not pinned to this booking.");
    }
}
