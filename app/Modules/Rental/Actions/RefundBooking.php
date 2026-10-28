<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Labels\MoneyLabel;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\PriceChangeReason;
use App\Modules\Rental\Enums\RefundReason;
use App\Modules\Rental\Exceptions\RefundRefused;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingPriceChange;
use App\Modules\Rental\Models\RentalBookingRefund;
use App\Modules\Rental\ShopTime;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-183: money for a cancelled booking was given back. A FACT with a person, not a payment: how much
 * (named by the manager, never derived from the booking), when, by whom. Nothing is reversed, because
 * the system never recorded a payment, and no balance is kept.
 *
 * Allowed only after a cancellation whose kind allows it ({@see CancellationKind::allowsRefund}),
 * i.e. force majeure. A client who backed out gets nothing back, and a cancellation with no recorded
 * kind (made before P-183) is unknown, so it gets nothing recorded either. Never called by anything but
 * a person: no rule in the system returns money by itself.
 *
 * P-196: a refund is also allowed for a booking that is NOT cancelled, when a replacement made it cheaper:
 * the ground is then the sum the replacements took off, read from the journal of sums
 * ({@see RentalBookingPriceChange}), and the ceiling is that sum minus what is already returned. For a cancelled
 * booking the basis is what the client paid: `total_price` plus what replacements took off it. The ground is
 * stored in `rental_booking_refunds.reason` and named in the order event. Extensions open nothing.
 *
 * P-186, the rules live HERE, inside the transaction after the booking row is locked, never in the
 * visibility of the button (a hidden button comes back with a reload, and the action stays open):
 *  - Several refunds per booking are allowed, because that is how the rental works: the owner decided
 *    (2026-10-10) that a booking may be refunded in parts, case by case. Each is its own fact with its
 *    own actor and time. (This corrects the first P-186 reading, "one booking, one refund", which was
 *    an assumption and not the owner's word.)
 *  - The ceiling MOVES: it is the booking's own `total_price` minus what is already refunded for it,
 *    compared in kopecks, so the sum of a booking's refunds never exceeds its cost. A refusal names
 *    the cost, the part already returned and the remainder. A booking whose price is not above zero
 *    has no known cost, and that refuses (never "anything goes").
 *  - An accidental repeat does not pass silently. The way to tell a deliberate second part from a
 *    repeated press: once a booking has a refund, the next one is recorded only when the caller
 *    states outright that it is another part ($anotherPart, on the screen a toggle "this is one more
 *    refund, not a repeated press"). Without it the action refuses and names the earlier refunds and
 *    the remainder. A person has to say it, a timer or an amount match would guess; and since the
 *    check is here, a reload or a second click cannot walk around it.
 * The amount stays the manager's word: nothing is derived, only the impossible is refused.
 * One transaction: the row and the event of the order with the actor (ADR 0013).
 */
final class RefundBooking
{
    /** The `note` column is 255. */
    public const MAX_NOTE = 255;

    /**
     * P-196: how much replacements took off the booking's sum, in kopecks, from the JOURNAL of sums
     * (never from `total_price`, which is overwritten, nor from the note, which is rounded text). Net:
     * a cheaper replacement and a dearer one after it cancel out; never below zero. Extensions are not
     * counted: whatever they do to the sum, they are not a ground for a refund.
     */
    public static function reducedByReplacementCents(RentalBooking $booking): int
    {
        if (array_key_exists('replacement_reduced', $booking->getAttributes())) {
            // The list query already summed the journal (same rows, same rule), so the screen costs no query per row.
            return max((int) round((float) $booking->getAttributes()['replacement_reduced'] * 100), 0);
        }

        $net = RentalBookingPriceChange::query()->where('booking_id', $booking->getKey())
            ->where('reason', PriceChangeReason::Replacement->value)->get()
            ->sum(fn (RentalBookingPriceChange $c): int => (int) round((float) $c->was_total * 100) - (int) round((float) $c->now_total * 100));

        return max((int) $net, 0);
    }

    /** P-196: may a refund be offered for this booking at all (the button); the rules themselves are in the action. */
    public static function isOpenFor(RentalBooking $booking): bool
    {
        return $booking->status === BookingStatus::Cancelled
            ? $booking->cancellation_kind?->allowsRefund() === true
            : self::reducedByReplacementCents($booking) > 0;
    }

    public function __invoke(RentalBooking $booking, User $actor, float $amount, ?string $note = null, bool $anotherPart = false): RentalBookingRefund
    {
        if (! $booking->exists || ! $actor->exists) {
            throw new InvalidArgumentException('A refund is recorded for a stored booking by a stored actor.');
        }
        if ($amount <= 0) {
            throw RefundRefused::amountMissing();
        }
        $note = $note === null ? null : trim($note);
        $note = $note === '' ? null : $note;
        if ($note !== null && mb_strlen($note) > self::MAX_NOTE) {
            throw RefundRefused::noteTooLong(self::MAX_NOTE);
        }

        return DB::transaction(function () use ($booking, $actor, $amount, $note, $anotherPart): RentalBookingRefund {
            $current = RentalBooking::query()->lockForUpdate()->findOrFail($booking->getKey());
            $reducedCents = self::reducedByReplacementCents($current);
            if ($current->status === BookingStatus::Cancelled) {
                if ($current->cancellation_kind === null || ! $current->cancellation_kind->allowsRefund()) {
                    throw RefundRefused::kindDoesNotAllow($current->cancellation_kind?->value);
                }

                $costCents = (int) round((float) $current->total_price * 100);
                if ($current->total_price === null || $costCents <= 0) {
                    throw RefundRefused::costUnknown();
                }
                // What the client paid: the sum now, plus what a replacement took off it (P-196).
                $basisCents = $costCents + $reducedCents;
                $reason = RefundReason::Cancellation;
            } else {
                if ($reducedCents <= 0) {
                    throw RefundRefused::notCancelled($current->status->value);
                }
                $basisCents = $reducedCents;
                $reason = RefundReason::Replacement;
            }

            $earlier = RentalBookingRefund::query()->where('booking_id', $current->getKey())->with('refundedBy')->orderBy('id')->get();
            $returnedCents = (int) $earlier->sum(fn (RentalBookingRefund $r): int => (int) round((float) $r->amount * 100));
            $leftCents = $basisCents - $returnedCents;
            $money = fn (int $cents): string => number_format($cents / 100, 0, '.', ' ');

            if ((int) round(round($amount, 2) * 100) > $leftCents) {
                $shown = number_format($amount, 0, '.', ' ');
                throw $reason === RefundReason::Replacement
                    ? RefundRefused::aboveReduction($shown, $money($basisCents), $money($returnedCents), $money(max($leftCents, 0)))
                    : RefundRefused::aboveRemainder($shown, $money($basisCents), $money($returnedCents), $money(max($leftCents, 0)));
            }

            if ($earlier->isNotEmpty() && ! $anotherPart) {
                $last = $earlier->last();
                throw RefundRefused::looksLikeRepeat(
                    $earlier->count(),
                    ShopTime::format($last->refunded_at),
                    number_format((float) $last->amount, 0, '.', ' '),
                    $last->refundedBy?->name,
                    $money($leftCents),
                );
            }

            $now = now();
            $refund = RentalBookingRefund::create([
                'booking_id' => $current->getKey(),
                'amount' => round($amount, 2),
                'refunded_at' => $now,
                'refunded_by' => $actor->getKey(),
                'reason' => $reason,
                'note' => $note,
            ]);

            OrderEvent::create([
                'order_id' => $current->order_id,
                'type' => OrderEventType::MoneyRefunded,
                'actor_id' => $actor->getKey(),
                'occurred_at' => $now,
                'note' => "Бронь #{$current->getKey()}".($reason === RefundReason::Replacement ? ' (різниця після заміни)' : '').': '.MoneyLabel::whole($amount).($note === null ? '' : ". {$note}"),
            ]);

            return $refund;
        });
    }
}
