<?php

namespace App\Modules\Rental\Exceptions;

use RuntimeException;

/** P-183: the refusals of recording a refund, an offer of other gear, or an answer to it. */
final class RefundRefused extends RuntimeException
{
    public static function notCancelled(string $status): self
    {
        return new self("Money is returned for a cancelled booking; this one is {$status}.");
    }

    public static function kindDoesNotAllow(?string $kind): self
    {
        return new self($kind === null
            ? 'The kind of this cancellation is unknown, so no refund is recorded against it.'
            : "A cancellation of kind {$kind} gives no refund.");
    }

    public static function amountMissing(): self
    {
        return new self('A refund needs the amount the manager named, above zero.');
    }

    /**
     * P-186: the ceiling moves. The sum of a booking's refunds never exceeds its cost, so the refusal
     * names the cost, what is already returned and what is left.
     */
    public static function aboveRemainder(string $amount, string $cost, string $returned, string $left): self
    {
        return new self("Повернення {$amount} грн більше за залишок: бронь коштує {$cost} грн, уже повернуто {$returned} грн, ще можна повернути {$left} грн.");
    }

    /** P-196: the ceiling after a cheaper replacement is the difference, not the cost. */
    public static function aboveReduction(string $amount, string $reduced, string $returned, string $left): self
    {
        return new self("Повернення {$amount} грн більше за різницю після заміни: заміна здешевила бронь на {$reduced} грн, уже повернуто {$returned} грн, ще можна повернути {$left} грн.");
    }

    /**
     * P-186: a booking may be refunded in parts, but a second record without the caller saying so is
     * most likely a repeated press. Names the latest earlier refund and the remainder.
     */
    public static function looksLikeRepeat(int $count, string $when, string $amount, ?string $by, string $left): self
    {
        return new self("За цю бронь уже є повернення ({$count}), останнє {$when}: {$amount} грн".($by === null ? '' : ", записав {$by}").". Якщо це ще одне повернення, а не повторне натискання, підтвердьте це; ще можна повернути {$left} грн. Нічого не записано.");
    }

    /** P-186: with no known cost there is no ceiling, and "no ceiling" is not permission. */
    public static function costUnknown(): self
    {
        return new self('Вартість цієї броні невідома (не більше нуля), тож перевірити, чи не більше повертається за неї, нема з чим. Повернення не записано.');
    }

    public static function noteTooLong(int $max): self
    {
        return new self("The note is longer than {$max} characters.");
    }

    public static function offerNeedsWords(): self
    {
        return new self('An offer needs the other gear named in words.');
    }

    public static function notOfferable(string $status): self
    {
        return new self("Other gear is offered for a booking that is still to be issued; this one is {$status}.");
    }

    public static function offerAlreadyOpen(): self
    {
        return new self('The earlier offer has no answer yet.');
    }

    public static function offerAlreadyAnswered(): self
    {
        return new self('This offer is already answered.');
    }
}
