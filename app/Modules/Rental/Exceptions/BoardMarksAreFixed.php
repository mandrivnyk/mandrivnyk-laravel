<?php

namespace App\Modules\Rental\Exceptions;

use RuntimeException;

/**
 * P-178: the answer to a forged request that tries to add, remove or recode a board mark.
 * The form has no such control; this is for a request that does not come from the form.
 */
final class BoardMarksAreFixed extends RuntimeException
{
    public const MESSAGE = 'Букву й пояснення позначки можна змінити, завести нову позначку або вилучити наявну — ні: набір з чотирьох позначок (початок, кінець, усна бронь, закріплено) — це те, що вміє показувати дошка, а не напис.';

    public static function make(): self
    {
        return new self(self::MESSAGE);
    }
}
