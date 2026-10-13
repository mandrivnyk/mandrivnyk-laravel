<?php

namespace App\Access\Actions;

use App\Access\AccessJournal;
use App\Access\Power;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * P-248 / ADR 0031 item 1: the owner makes a named role from the closed list of powers. The code
 * is a short key made here (a person names the role, not the key); the built-in flag is never set
 * by hand.
 */
final class CreateRole
{
    /**
     * @param  list<Power|string>  $powers
     */
    public function __invoke(?User $actor, string $name, array $powers): Role
    {
        AccessGuard::onlyFullAccess($actor);

        return DB::transaction(function () use ($actor, $name, $powers) {
            do {
                $code = 'r'.Str::lower(Str::random(10));
            } while (Role::query()->whereKey($code)->exists());

            $role = Role::create(['code' => $code, 'name' => $name, 'is_builtin' => false]);
            $role->setPowers($powers);
            AccessJournal::roleCreated($actor, $role);

            return $role;
        });
    }
}
