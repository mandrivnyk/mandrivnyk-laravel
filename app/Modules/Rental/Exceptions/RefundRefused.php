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

    /** P-186: one booking, one refund. Names the first one: when, how much, by whom. */
    public static function alreadyRefunded(string $when, string $amount, ?string $by): self
    {
        return new self("Повернення за цю бронь уже записане {$when}: {$amount} грн".($by === null ? '' : ", записав {$by}").'. Одній броні — одне повернення, друге не записується.');
    }

    /** P-186: the ceiling is what the booking costs; above it nothing is recorded. */
    public static function aboveCost(string $amount, string $cost): self
    {
        return new self("Повернення {$amount} грн більше за вартість броні ({$cost} грн). Більше, ніж коштувала бронь, повернути не можна; менше — можна.");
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
