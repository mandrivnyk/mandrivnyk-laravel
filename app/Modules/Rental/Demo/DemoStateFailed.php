<?php

namespace App\Modules\Rental\Demo;

use RuntimeException;

/** P-212: an action refused while a demo state was being built; names the step and the refusal. */
final class DemoStateFailed extends RuntimeException
{
    public static function at(string $step, \Throwable $previous): self
    {
        return new self("Step \"{$step}\" was refused by its action: ".$previous::class.': '.$previous->getMessage(), 0, $previous);
    }
}
