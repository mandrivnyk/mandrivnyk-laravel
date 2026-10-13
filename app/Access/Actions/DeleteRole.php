<?php

namespace App\Access\Actions;

use App\Access\AccessJournal;
use App\Access\AccessRefused;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * P-248 / ADR 0031 item 5: the built-in role is never deleted, and neither is a role somebody
 * still holds (the foreign key says the same; this says it in words before the database does).
 */
final class DeleteRole
{
    public function __invoke(?User $actor, Role $role): void
    {
        AccessGuard::onlyFullAccess($actor);

        if ($role->is_builtin) {
            throw new AccessRefused('Вбудовану роль повного доступу не видаляють.');
        }

        if (User::query()->where('role', $role->code)->exists()) {
            throw new AccessRefused('Роль, яку хтось має, не видаляють: спершу змініть роль цих користувачів.');
        }

        DB::transaction(function () use ($actor, $role) {
            $role->delete();
            AccessJournal::roleDeleted($actor, $role);
        });
    }
}
