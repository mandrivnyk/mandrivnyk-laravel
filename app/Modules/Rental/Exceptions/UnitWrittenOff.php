<?php

namespace App\Modules\Rental\Exceptions;

use RuntimeException;

/**
 * M-13: a written-off unit does not come back. The screen hides the actions on it;
 * this is the refusal on the server side, for a forged request.
 */
final class UnitWrittenOff extends RuntimeException
{
    public static function make(string $inventoryNo): self
    {
        return new self("Unit {$inventoryNo} is written off: its status does not change any more.");
    }
}
