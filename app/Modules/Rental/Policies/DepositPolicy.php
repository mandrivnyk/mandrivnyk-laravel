<?php

namespace App\Modules\Rental\Policies;

use App\Access\PowerLayout;
use App\Models\User;
use App\Modules\Rental\Models\Deposit;

/**
 * P-168 / ADR 0028: the deposits of clients are as private as their orders. Full access only;
 * no create and no delete from the list (a deposit is taken from the order's card, and is never
 * deleted: it is closed). `update` stands for "take, return, withhold".
 */
class DepositPolicy
{
    public function viewAny(User $user): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function view(User $user, Deposit $deposit): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function update(User $user, Deposit $deposit): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }
}
