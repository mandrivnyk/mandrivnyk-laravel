<?php

namespace App\Modules\Rental\Exceptions;

use App\Support\PanelMessage;
use RuntimeException;

/** P-187: the refusals of changing what a booking is for after the client accepted other gear. */
final class ReplacementRefused extends RuntimeException
{
    use PanelMessage;

    public static function unitOut(): self
    {
        return new self('Річ за цією бронню вже видана, тож бронь на інший товар не переводиться. Спершу річ приймають (приймання й огляд), потім заміна.');
    }

    public static function sameProduct(): self
    {
        return new self('Бронь уже на цей товар, міняти нічого.');
    }

    public static function notRentable(string $name): self
    {
        return new self('Товар «:name» не здається в прокат: бронь на нього не переводиться.', ['name' => $name]);
    }

    public static function notPriced(string $name): self
    {
        return new self('Для товару «:name» на ці дати не налаштовано тариф прокату: нову ціну порахувати нема з чого, бронь не змінено.', ['name' => $name]);
    }

    public static function dateBeforeStart(string $from, string $to): self
    {
        return new self('Нова дата повернення :to раніше за початок прокату :from.', ['to' => $to, 'from' => $from]);
    }

    public static function noModel(): self
    {
        return new self('Бронь без товару не переводиться на інший.');
    }
}
