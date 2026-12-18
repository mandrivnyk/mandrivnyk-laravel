<?php

namespace App\Modules\Rental\Exceptions;

use App\Support\PanelMessage;
use DomainException;

/**
 * P-232: what cancelling a mistaken issue refuses. Every message names the cause in words the
 * screen can show as it is.
 */
final class IssueCancelRefused extends DomainException
{
    use PanelMessage;

    public static function notIssued(): self
    {
        return new self('Скасувати можна лише видачу: бронь не у стані «видано», тож скасовувати нічого.');
    }

    public static function unitNotIssued(string $inventoryNo): self
    {
        return new self('Одиниця :inventoryNo під цією бронню не видана: скасовувати нічого.', ['inventoryNo' => $inventoryNo]);
    }

    public static function reasonMissing(): self
    {
        return new self('Скасування видачі без причини не буває: скажіть словами, що сталося.');
    }

    public static function reasonTooLong(int $max): self
    {
        return new self('Причина довша за :max знаків.', ['max' => $max]);
    }

    public static function depositHeld(): self
    {
        return new self('На замовленні є взята застава. Спершу поверніть її на картці замовлення, а потім скасовуйте видачу: інакше застава лишиться за річчю, якої клієнт не отримував.');
    }

    public static function onTheRoad(string $inventoryNo): self
    {
        return new self('Одиниця :inventoryNo у дорозі до клієнта або назад, тож видача не помилкова. Спершу закрийте дорогу підтвердженням прибуття.', ['inventoryNo' => $inventoryNo]);
    }

    public static function noIssueRecord(string $inventoryNo): self
    {
        return new self('У журналі одиниці :inventoryNo немає запису про цю видачу (вона не з цієї системи), тож невідомо, у який стан повертати. Скасувати її тут не можна.', ['inventoryNo' => $inventoryNo]);
    }

    public static function noPreviousStatus(): self
    {
        return new self('У журналі броні немає запису про видачу, тож невідомо, з якого стану її видали. Скасувати видачу тут не можна.');
    }
}
