<?php

namespace App\Modules\Rental\Actions;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Models\Deposit;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-168 (ADR 0015): the whole deposit goes back. `Held -> Returned`; the returned amount is the
 * held one (a document has none), with time and person, and the order gets an event with the
 * actor (ADR 0013). A part withheld is {@see WithholdDeposit}, never this.
 *
 * The status is the manager's claim, not a bank's: the system records what a person said.
 */
final class ReturnDeposit
{
    public function __invoke(Deposit $deposit, User $actor): Deposit
    {
        if (! $deposit->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Return needs a stored deposit and actor.');
        }

        return DB::transaction(function () use ($deposit, $actor): Deposit {
            $current = Deposit::query()->lockForUpdate()->findOrFail($deposit->getKey());
            if ($current->status !== DepositStatus::Held) {
                throw DepositRefused::notHeld();
            }
            if (Order::query()->whereKey($current->order_id)->value('legacy_id') !== null) {
                throw DepositRefused::importedOrder();
            }

            $now = now();
            $current->status = DepositStatus::Returned;
            $current->returned_amount = $current->kind === DepositKind::Document ? null : $current->held_amount;
            $current->returned_at = $now;
            $current->returned_by = $actor->getKey();
            $current->save();

            OrderEvent::create([
                'order_id' => $current->order_id,
                'type' => OrderEventType::DepositReturned,
                'actor_id' => $actor->getKey(),
                'occurred_at' => $now,
                'note' => $current->kind === DepositKind::Document
                    ? "Документ повернуто: {$current->document_kind}"
                    : 'Повернуто повністю: '.TakeDeposit::kindWord($current->kind).' '.OrderCardPresenter::money($current->held_amount),
            ]);

            $deposit->setRawAttributes($current->getAttributes(), true);

            return $deposit;
        });
    }
}
