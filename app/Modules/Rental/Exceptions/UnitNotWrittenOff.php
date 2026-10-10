<?php

namespace App\Modules\Rental\Exceptions;

use RuntimeException;

/**
 * P-190: only a written-off unit is reinstated; anything else has nothing to come back from.
 */
final class UnitNotWrittenOff extends RuntimeException
{
    public static function make(string $inventoryNo): self
    {
        return new self("Unit {$inventoryNo} is not written off: there is nothing to reinstate.");
    }
}
