<?php

namespace App\Access;

use LogicException;

/**
 * P-248 / ADR 0031 item 3: an ability or a screen that no power owns is neither allowed nor
 * forbidden. It stops. A green build cannot reach this (PowerLayoutTest), so seeing it in
 * production means the layout test was skipped.
 */
class UnhomedAbility extends LogicException
{
    public static function for(string $item): self
    {
        return new self("«{$item}» не належить жодному повноваженню: визначте його дім у App\\Access\\PowerLayout, перш ніж його питати.");
    }
}
