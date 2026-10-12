<?php

namespace App\Modules\Rental\Policies;

use App\Access\PowerLayout;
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
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function view(User $user, FleetUnit $unit): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function create(User $user): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function update(User $user, FleetUnit $unit): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function inspect(User $user, FleetUnit $unit): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    /** P-190: taking a written-off unit back into the park. */
    public function reinstate(User $user, FleetUnit $unit): bool
    {
        return PowerLayout::grants($user, self::class, __FUNCTION__);
    }

    public function delete(User $user, FleetUnit $unit): bool
    {
        return false;
    }
}
