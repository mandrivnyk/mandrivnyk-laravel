<?php

namespace App\Access\Actions;

use App\Access\AccessJournal;
use App\Models\User;

/**
 * P-248 / ADR 0031 item 7: access is taken away, the user stays. They stand as the actor in the
 * journals (ADR 0013), so the row is never deleted ({@see User::booted()}). Revoking removes the
 * role, and that is all: the panel lets in by the powers of the role (P-249).
 */
final class RevokeAccess
{
    public function __invoke(?User $actor, User $target): User
    {
        AccessGuard::onlyFullAccess($actor);

        return AccessGuard::keepingSomeoneInCharge(function () use ($actor, $target) {
            $target->role = null;
            $target->save();
            AccessJournal::revoked($actor, $target);

            return $target;
        }, $target);
    }
}
