<?php

namespace App\Modules\Customers\Policies;

use App\Access\PowerLayout;
use App\Models\User;
use App\Modules\Customers\Models\Client;

/**
 * P-67 / ADR 0028: clients are personal data; only full access sees them.
 */
class ClientPolicy
{
    public function viewAny(User $user): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function view(User $user, Client $client): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    /** P-426: take back a claim that gave this client's history to an account. A write, so its own ability, under the same power. */
    public function revokeClaim(User $user, Client $client): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }
}
