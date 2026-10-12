<?php

namespace App\Console\Commands;

use App\Access\AccessRefused;
use App\Access\Actions\AssignRole;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * P-67 / ADR 0028: a way to give or take away a role (P-248: the role is a row of `roles`; the change goes
 * through {@see AssignRole}, so the last holder of full access cannot be removed from here either). P-249: the role is also the panel
 * pass, so giving one with powers lets the user in and taking it away shuts the door.
 */
class UserRoleCommand extends Command
{
    protected $signature = 'user:role {email} {role? : the code of a row in `roles`, e.g. full_access or catalogue_only} {--revoke : Remove the role (no access to personal data)}';

    protected $description = 'Set or remove the role (users.role) of a user by email';

    public function handle(): int
    {
        $email = $this->argument('email');
        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("No user found with email [{$email}].");

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            try {
                app(AssignRole::class)(null, $user, null);
            } catch (AccessRefused $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->info("Removed the role from {$user->email}.");

            return self::SUCCESS;
        }

        $role = Role::find((string) $this->argument('role'));

        if (! $role) {
            $allowed = Role::query()->orderBy('code')->pluck('code')->implode(', ');
            $this->error("Unknown role [{$this->argument('role')}]. Use one of: {$allowed}, or --revoke.");

            return self::FAILURE;
        }

        try {
            app(AssignRole::class)(null, $user, $role->code);
        } catch (AccessRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Set role {$role->code} for {$user->email}.");

        return self::SUCCESS;
    }
}
