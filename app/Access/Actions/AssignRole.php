<?php

namespace App\Access\Actions;

use App\Models\Role;
use App\Models\User;
use InvalidArgumentException;

/**
 * P-248 / ADR 0031: gives a user a role, or takes the role away (null). The role is the panel pass too (P-249):
 * a role with powers lets in, no role or an empty one does not.
 */
final class AssignRole
{
    public function __invoke(?User $actor, User $target, ?string $roleCode): User
    {
        AccessGuard::onlyFullAccess($actor);

        if ($roleCode !== null && ! Role::query()->whereKey($roleCode)->exists()) {
            throw new InvalidArgumentException("Ролі [{$roleCode}] немає.");
        }

        return AccessGuard::keepingSomeoneInCharge(function () use ($target, $roleCode) {
            $target->role = $roleCode;
            $target->save();

            return $target;
        }, $target);
    }
}
