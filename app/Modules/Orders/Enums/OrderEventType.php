<?php

namespace App\Modules\Orders\Enums;

/**
 * What happened to an order (P-63). The words are legacy's `action_id`: they
 * describe an action, and there is nothing to invent for them. Stored as
 * `varchar(16)`, never a database enum (CLAUDE.md); our own future events add
 * their own values here.
 */
enum OrderEventType: string
{
    case Create = 'create';
    case Process = 'process';
    case Pay = 'pay';
    case Complete = 'complete';
    case Ship = 'ship';
    case Edit = 'edit';
    case Comment = 'comment';
    case Delete = 'delete';
    case Restore = 'restore';

    /** P-83: written by the application only; always has an actor (see OrderEvent). */
    case Transition = 'transition';

    /**
     * P-168 (ADR 0015, ADR 0013): the deposit of the order changed hands. Written by the application
     * only, so each always has an actor (see OrderEvent). The values fit `varchar(16)` exactly.
     */
    case DepositHeld = 'deposit_held';
    case DepositReturned = 'deposit_returned';
    case DepositWithheld = 'deposit_withheld';

    /** @return list<self> events of the deposit's life */
    public static function deposit(): array
    {
        return [self::DepositHeld, self::DepositReturned, self::DepositWithheld];
    }
}
