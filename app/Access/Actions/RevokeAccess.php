<?php

namespace App\Access\Actions;

use App\Models\User;

/**
 * P-248 / ADR 0031 item 7: access is taken away, the user stays. They stand as the actor in the
 * journals (ADR 0013), so the row is never deleted ({@see User::booted()}). Revoking removes the
 * role and the panel pass together: a user kept in the panel with no role would still be inside.
 */
final class RevokeAccess
{
    public function __invoke(?User $actor, User $target): User
    {
        AccessGuard::onlyFullAccess($actor);

        return AccessGuard::keepingSomeoneInCharge(function () use ($target) {
            $target->role = null;
            $target->is_staff = false;
            $target->save();

            return $target;
        }, $target);
    }
}
