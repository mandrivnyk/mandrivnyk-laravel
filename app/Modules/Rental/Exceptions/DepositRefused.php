<?php

namespace App\Modules\Rental\Exceptions;

use App\Support\PanelMessage;
use DomainException;

/**
 * P-168: what the deposit actions refuse. Every message names the cause in words the
 * screen can show as it is.
 */
final class DepositRefused extends DomainException
{
    use PanelMessage;

    public static function importedOrder(): self
    {
        return new self('Заставу перенесеного замовлення тут не беруть і не повертають. Це копія зі старої адмінки, яка до перемикання лишається системою обліку (ADR 0029).');
    }

    public static function beforeIssue(): self
    {
        return new self('Заставу беруть при видачі, а не раніше: з цього замовлення ще нічого не видано. Статус замовлення «Видано» речей не видає: їх видають на екрані «Видача й повернення», дією «Видати» в рядку броні. Після першої виданої речі беріть заставу.');
    }

    public static function notHeld(): self
    {
        return new self('Заставу вже закрито або ще не взято: повернути чи утримати можна лише ту, що на руках.');
    }

    public static function amountMissing(): self
    {
        return new self('Скільки взято — сума обовʼязкова й більша за нуль.');
    }

    public static function documentKindMissing(): self
    {
        return new self('Який документ узято — вид обовʼязковий (номер документа не зберігається).');
    }

    public static function documentHasNoAmount(): self
    {
        return new self('У документа немає суми.');
    }

    public static function documentCannotBeWithheld(): self
    {
        return new self('Документ утримати не можна, навіть частково: він або в нас, або повернутий (ADR 0015).');
    }

    public static function returnedOutOfRange(): self
    {
        return new self('Повернути можна від нуля до взятої суми, а не більше.');
    }

    public static function reasonMissing(): self
    {
        return new self('Утримання без причини не буває: скажіть, за що утримано.');
    }

    public static function reasonTooLong(int $max): self
    {
        return new self('Причина довша за :max знаків.', ['max' => $max]);
    }

    public static function unitMissing(): self
    {
        return new self('Утримання без одиниці не буває: вкажіть, за якою річчю утримано.');
    }

    public static function nothingWithheld(): self
    {
        return new self('Утримувати нічого: повернуто стільки, скільки взято. Це повне повернення.');
    }

    /** P-270: the second taking on one order is refused, and the refusal says what is already there. */
    public static function alreadyTaken(string $what): self
    {
        return new self('За цим замовленням уже взято: :what. Другий раз заставу на те саме замовлення не беруть; зайве закрийте поверненням чи утриманням.', ['what' => $what]);
    }

    public static function nothingHeld(): self
    {
        return new self('На руках за цим замовленням нічого немає: повертати нічого.');
    }
}
