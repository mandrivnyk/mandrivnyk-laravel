<?php

namespace App\Modules\Orders\Exceptions;

use RuntimeException;

/**
 * P-91: the server's answer to a forged request that tries to add, remove or
 * recode a status. The form has no such control; this is for a request that
 * does not come from the form.
 */
final class OrderStatusesAreFixed extends RuntimeException
{
    public const MESSAGE = 'Перейменувати статус можна, завести новий або видалити наявний — ні: статус — це не напис, а правило (сила щабля, зайнятість одиниці, зіставлення з бронюванням, ADR 0010). Для нового статусу потрібна зміна цього рішення.';

    public static function make(): self
    {
        return new self(self::MESSAGE);
    }

    /** P-680: what the screens of the panel say; the constant stays Ukrainian (a test and the page read it). */
    public static function translated(): string
    {
        return __(self::MESSAGE);
    }
}
