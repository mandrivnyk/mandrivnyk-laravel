<?php

namespace App\Access\Actions;

use App\Access\AccessJournal;
use App\Access\AccessRefused;
use App\Access\Power;
use App\Models\Role;
use App\Models\User;

/**
 * P-248 / ADR 0031 items 5-6: renames a role and replaces its powers. The built-in full-access
 * role is not edited, and a change that would leave nobody with full access is undone.
 */
final class UpdateRole
{
    /**
     * @param  list<Power|string>  $powers
     */
    public function __invoke(?User $actor, Role $role, string $name, array $powers): Role
    {
        AccessGuard::onlyFullAccess($actor);

        if ($role->is_builtin) {
            throw new AccessRefused('Вбудовану роль повного доступу не редагують.');
        }

        return AccessGuard::keepingSomeoneInCharge(function () use ($actor, $role, $name, $powers) {
            $oldName = $role->name;
            $before = $role->powers();
            $role->update(['name' => $name]);
            $role->setPowers($powers);
            AccessJournal::roleUpdated($actor, $role, $oldName, $before, $role->powers());

            return $role;
        }, $role);
    }
}
