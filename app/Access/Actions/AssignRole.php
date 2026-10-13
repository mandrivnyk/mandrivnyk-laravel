<?php

namespace App\Access\Actions;

use App\Access\AccessJournal;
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

        $role = $roleCode === null ? null : Role::query()->find($roleCode);
        if ($roleCode !== null && $role === null) {
            throw new InvalidArgumentException("Ролі [{$roleCode}] немає.");
        }

        return AccessGuard::keepingSomeoneInCharge(function () use ($actor, $target, $roleCode, $role) {
            $target->role = $roleCode;
            $target->save();
            $role === null ? AccessJournal::revoked($actor, $target) : AccessJournal::granted($actor, $target, $role);

            return $target;
        }, $target);
    }
}
