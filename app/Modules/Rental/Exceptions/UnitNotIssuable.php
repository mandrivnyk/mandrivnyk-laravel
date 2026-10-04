<?php

namespace App\Modules\Rental\Exceptions;

use RuntimeException;

/**
 * P-103: the one refusal in issue and return. A unit that is not `ready`, or is
 * still out, is not handed over unless the manager insists with a reason.
 */
final class UnitNotIssuable extends RuntimeException
{
    public static function make(string $inventoryNo, string $why): self
    {
        return new self("Unit {$inventoryNo} cannot be issued: {$why}. Insist explicitly with a reason to issue it anyway.");
    }

    public static function reasonMissing(): self
    {
        return new self('Insisting on a unit that is not ready needs a reason.');
    }
}
