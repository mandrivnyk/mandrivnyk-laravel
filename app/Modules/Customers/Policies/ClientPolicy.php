<?php

namespace App\Modules\Customers\Policies;

use App\Models\User;
use App\Modules\Customers\Models\Client;

/**
 * P-67 / ADR 0028: clients are personal data; only full access sees them.
 */
class ClientPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasFullAccess();
    }

    public function view(User $user, Client $client): bool
    {
        return $user->hasFullAccess();
    }
}
