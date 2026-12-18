<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Deposit\DepositSets;
use App\Modules\Rental\Deposit\DepositTaking;
use App\Modules\Rental\Deposit\DepositWords;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Models\Deposit;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-270: what the form does when the client leaves a deposit: one choice, one taking, once per order.
 *
 * The rows are still {@see TakeDeposit}'s (it checks the issue, the imported order, writes the row and
 * the event). This adds the two things the form needs and the low-level call must not have:
 *  - a second taking on the same order is refused, naming what is already there (owner, 2026-10-13);
 *  - money plus a document is written as ONE taking: the money row, then the document row, in one
 *    transaction with one `held_at`, which is what {@see DepositSets} reads back.
 *    The money row's expected sum is the sum WITH a document, said outright (`withDocument`), because the
 *    document row it would otherwise be derived from does not exist yet when the money row is written.
 *
 * `$amount` is what the manager says was taken; the rule only proposed it.
 *
 * @return list<Deposit> the rows written, money first
 */
final class TakeOrderDeposit
{
    /** @return list<Deposit> */
    public function __invoke(Order $order, DepositTaking $taking, User $actor, ?float $amount, ?string $documentKind = null): array
    {
        if (! $order->exists || ! $actor->exists) {
            throw new InvalidArgumentException('A deposit is taken for a stored order by a stored actor.');
        }

        // The refusals of a missing sum or document kind are TakeDeposit's own; the transaction is what makes a
        // refused document take the money row back with it (a taking is whole or it is nothing).
        $documentKind = $documentKind === null ? null : trim($documentKind);

        return DB::transaction(function () use ($order, $taking, $actor, $amount, $documentKind): array {
            // The order row is the lock two simultaneous takings queue on, as in TakeDeposit.
            Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $taken = Deposit::query()->where('order_id', $order->getKey())->orderBy('id')->get();
            if ($taken->isNotEmpty()) {
                throw DepositRefused::alreadyTaken($taken->map(fn (Deposit $d): string => DepositWords::what($d, 'uk').' ('.mb_strtolower(DepositWords::status($d->status, 'uk')).')')->implode(', '));
            }

            $at = now();
            $take = new TakeDeposit;
            $money = $take($order, $taking->money(), $actor, $amount, null, $at, $taking->withDocument());
            $document = $taking->withDocument()
                ? $take($order, DepositKind::Document, $actor, null, $documentKind, $at)
                : null;

            return $document === null ? [$money] : [$money, $document];
        });
    }
}
