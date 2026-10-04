<?php

namespace App\Modules\Rental\Policies;

use App\Models\User;
use App\Modules\Rental\Models\FleetUnit;

/**
 * P-101 / ADR 0028: the fleet register is for the full-access role only; no
 * role means no access. There is no delete: a unit leaves by being written off.
 */
class FleetUnitPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasFullAccess();
    }

    public function view(User $user, FleetUnit $unit): bool
    {
        return $user->hasFullAccess();
    }

    public function create(User $user): bool
    {
        return $user->hasFullAccess();
    }

    public function update(User $user, FleetUnit $unit): bool
    {
        return $user->hasFullAccess();
    }

    public function inspect(User $user, FleetUnit $unit): bool
    {
        return $user->hasFullAccess();
    }

    public function delete(User $user, FleetUnit $unit): bool
    {
        return false;
    }
}
