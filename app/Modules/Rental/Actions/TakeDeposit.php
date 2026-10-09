<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Deposit\DepositRule;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Models\Deposit;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-168 (ADR 0015): the client left something. One call is one row of `deposits` and one
 * event of the order with the actor (ADR 0013), in one transaction.
 *
 * Money (cash, transfer): `$amount` is what the manager says was taken, and it is stored as
 * it is, whatever the rule would have expected; `expected_amount` is what the order
 * expected at that moment. A document has no amount, only its kind: never a number (ADR 0015).
 * Cash plus a document is two calls.
 *
 * Expected, for money: the individual figure of the order when a person typed one (P-149);
 * else the full deposit of its lines, or, when a document is already held, the share of it that
 * the order's OWN recorded percent leaves (never today's settings). Lines without a known
 * deposit, or a document with no recorded percent, give null: unknown, never 0.
 *
 * The amount of the rule (P-149, {@see DepositRule}) is not computed here: the lines' stored
 * `deposit_amount` is only summed.
 *
 * Taking is not a condition of issuing: nothing here is called by {@see IssueUnit}.
 */
final class TakeDeposit
{
    public function __invoke(Order $order, DepositKind $kind, User $actor, ?float $amount = null, ?string $documentKind = null): Deposit
    {
        if (! $order->exists || ! $actor->exists) {
            throw new InvalidArgumentException('A deposit is taken for a stored order by a stored actor.');
        }

        $documentKind = $documentKind === null ? null : trim($documentKind);
        if ($kind === DepositKind::Document) {
            if ($amount !== null) {
                throw DepositRefused::documentHasNoAmount();
            }
            if ($documentKind === null || $documentKind === '') {
                throw DepositRefused::documentKindMissing();
            }
            if (mb_strlen($documentKind) > 64) {
                throw new InvalidArgumentException('The kind of the document is longer than 64 characters.');
            }
        } elseif ($amount === null || $amount <= 0) {
            throw DepositRefused::amountMissing();
        }

        return DB::transaction(function () use ($order, $kind, $actor, $amount, $documentKind): Deposit {
            $current = Order::query()->lockForUpdate()->with('items.rentalBooking', 'deposits')->findOrFail($order->getKey());
            if ($current->legacy_id !== null) {
                throw DepositRefused::importedOrder();
            }

            $now = now();
            $deposit = Deposit::create([
                'order_id' => $current->getKey(),
                'kind' => $kind,
                'status' => DepositStatus::Held,
                'expected_amount' => $kind === DepositKind::Document ? null : $this->expected($current),
                'held_amount' => $kind === DepositKind::Document ? null : round($amount, 2),
                'held_at' => $now,
                'held_by' => $actor->getKey(),
                'document_kind' => $kind === DepositKind::Document ? $documentKind : null,
            ]);

            OrderEvent::create([
                'order_id' => $current->getKey(),
                'type' => OrderEventType::DepositHeld,
                'actor_id' => $actor->getKey(),
                'occurred_at' => $now,
                'note' => $kind === DepositKind::Document
                    ? "Документ: {$documentKind}"
                    : self::kindWord($kind).' '.OrderCardPresenter::money($amount),
            ]);

            return $deposit;
        });
    }

    public static function kindWord(DepositKind $kind): string
    {
        return \App\Modules\Rental\Deposit\DepositWords::kind($kind);
    }

    /** What the order expects as a money deposit now; needs `items.rentalBooking` and `deposits` loaded. */
    public function expectedFor(Order $order): ?float
    {
        return $this->expected($order);
    }

    private function expected(Order $order): ?float
    {
        if ($order->deposit_custom_note !== null && $order->deposit_custom_amount !== null) {
            return round((float) $order->deposit_custom_amount, 2);
        }

        $amounts = $order->items->map(fn ($item) => $item->rentalBooking)->filter()->map(fn ($b) => $b->deposit_amount);
        if ($amounts->isEmpty() || $amounts->contains(fn ($a) => $a === null)) {
            return null;
        }
        $full = round((float) $amounts->sum(fn ($a) => (float) $a), 2);

        if (! $order->deposits->contains(fn (Deposit $d) => $d->kind === DepositKind::Document && $d->status === DepositStatus::Held)) {
            return $full;
        }

        return $order->deposit_document_percent === null ? null : DepositRule::moneyWithDocument($full, (int) $order->deposit_document_percent);
    }
}
