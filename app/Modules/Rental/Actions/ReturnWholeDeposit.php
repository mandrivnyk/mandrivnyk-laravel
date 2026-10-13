<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Models\Deposit;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-270: "return the whole deposit" of an order: every part still held goes back in one press, each
 * through {@see ReturnDeposit} (its own row, its own event with the actor), all in one transaction, so
 * either every part is returned or none is. Parts already closed are left as they are. A part to be
 * kept goes through {@see WithholdDeposit} first; this is only for the return in full.
 */
final class ReturnWholeDeposit
{
    /** @return list<Deposit> */
    public function __invoke(Order $order, User $actor): array
    {
        if (! $order->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Return needs a stored order and actor.');
        }

        return DB::transaction(function () use ($order, $actor): array {
            $held = Deposit::query()->where('order_id', $order->getKey())
                ->where('status', DepositStatus::Held->value)->orderBy('id')->lockForUpdate()->get();
            if ($held->isEmpty()) {
                throw DepositRefused::nothingHeld();
            }

            return $held->map(fn (Deposit $d): Deposit => (new ReturnDeposit)($d, $actor))->all();
        });
    }
}
