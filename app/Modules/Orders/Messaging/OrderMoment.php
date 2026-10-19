<?php

namespace App\Modules\Orders\Messaging;

/**
 * P-376: the two moments of an order that tell somebody, and whom. Legacy had fifteen notifications and kept
 * four switched on (measured by the owner in the production dump, 2026-10-19): `order.create` to the buyer
 * and to the store's administrator, `order.process` to the buyer, and `order.pay`. Three of them are here.
 * `order.pay` is not: the system has no payments (OrderEventType: `money_refunded` is a fact a person
 * recorded, not a posting). The other eleven legacy keeps off, and so do we - a new moment is a new case here.
 */
enum OrderMoment: string
{
    /** `order.create` - rows 1 and 2 of legacy's `shop_notification`. */
    case Created = 'created';

    /** `order.process` - row 3: the order is taken in hand. */
    case TakenIntoWork = 'taken';

    /** @return list<Recipient> */
    public function recipients(): array
    {
        return match ($this) {
            self::Created => [Recipient::Customer, Recipient::Manager],
            self::TakenIntoWork => [Recipient::Customer],
        };
    }
}
