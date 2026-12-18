<?php

namespace App\Modules\Rental\Exceptions;

use App\Support\PanelMessage;
use RuntimeException;

/**
 * P-169: the refusals of cancelling a booking.
 *
 * P-683: written in English in every language before; now the message is Ukrainian (as every refusal of the
 * rental is) and `translated()` says it in the language of the panel. The `:status` hole carries the code of
 * the status as the booking holds it - data, not a word.
 */
final class BookingNotCancellable extends RuntimeException
{
    use PanelMessage;

    public static function reasonMissing(): self
    {
        return new self('Скасування потребує причини словами.');
    }

    public static function reasonTooLong(int $max): self
    {
        return new self('Причина довша за :max знаків.', ['max' => $max]);
    }

    public static function notWithdrawable(string $status): self
    {
        return new self('Бронь у статусі «:status» не скасовується: видана повертається поверненням, а повернена вже історія.', ['status' => $status]);
    }
}
