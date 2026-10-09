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
use App\Modules\Rental\Models\FleetUnit;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * P-168 (ADR 0015): part of the deposit, or all of it, is kept, and the deposit is closed.
 *
 * Three sums, always summing to what was held: `returned_amount` + `withheld_amount` = `held_amount`.
 * Part returned -> `PartiallyReturned`; nothing returned -> `Withheld`. Withholding nothing is the
 * full return ({@see ReturnDeposit}) and is refused here. A document is never withheld, not even partly.
 *
 * What was kept is told in the open: the reason (text) and the fleet unit it is kept for are both
 * required, so the unit's journal and the money meet (ADR 0015, point 3). The order gets an event
 * with the actor; the reason lives on the deposit row, the event carries sums and the unit's
 * inventory number.
 */
final class WithholdDeposit
{
    public const MAX_REASON = 1000;

    public function __invoke(Deposit $deposit, User $actor, float $returnedAmount, ?string $reason, ?FleetUnit $unit): Deposit
    {
        if (! $deposit->exists || ! $actor->exists) {
            throw new InvalidArgumentException('Withholding needs a stored deposit and actor.');
        }
        if ($deposit->kind === DepositKind::Document) {
            throw DepositRefused::documentCannotBeWithheld();
        }

        $reason = $reason === null ? '' : trim($reason);
        if ($reason === '') {
            throw DepositRefused::reasonMissing();
        }
        if (mb_strlen($reason) > self::MAX_REASON) {
            throw DepositRefused::reasonTooLong(self::MAX_REASON);
        }
        if ($unit === null || ! $unit->exists) {
            throw DepositRefused::unitMissing();
        }

        return DB::transaction(function () use ($deposit, $actor, $returnedAmount, $reason, $unit): Deposit {
            $current = Deposit::query()->lockForUpdate()->findOrFail($deposit->getKey());
            if ($current->status !== DepositStatus::Held) {
                throw DepositRefused::notHeld();
            }
            if ($current->kind === DepositKind::Document) {
                throw DepositRefused::documentCannotBeWithheld();
            }
            if (Order::query()->whereKey($current->order_id)->value('legacy_id') !== null) {
                throw DepositRefused::importedOrder();
            }

            $held = (int) round((float) $current->held_amount * 100);
            $returned = (int) round($returnedAmount * 100);
            if ($returned < 0 || $returned > $held) {
                throw DepositRefused::returnedOutOfRange();
            }
            if ($returned === $held) {
                throw DepositRefused::nothingWithheld();
            }

            $now = now();
            $current->status = $returned === 0 ? DepositStatus::Withheld : DepositStatus::PartiallyReturned;
            $current->returned_amount = $returned / 100;
            $current->withheld_amount = ($held - $returned) / 100;
            $current->withheld_reason = $reason;
            $current->withheld_fleet_unit_id = $unit->getKey();
            $current->returned_at = $now;
            $current->returned_by = $actor->getKey();
            $current->save();

            OrderEvent::create([
                'order_id' => $current->order_id,
                'type' => OrderEventType::DepositWithheld,
                'actor_id' => $actor->getKey(),
                'occurred_at' => $now,
                'note' => 'Утримано '.OrderCardPresenter::money($current->withheld_amount)
                    .', повернуто '.OrderCardPresenter::money($current->returned_amount)
                    .'; одиниця '.$unit->inventory_no,
            ]);

            $deposit->setRawAttributes($current->getAttributes(), true);

            return $deposit;
        });
    }
}
