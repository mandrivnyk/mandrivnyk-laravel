<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * P-67 / ADR 0028: the only way to give or take away a role. Sibling of
 * `user:staff`, which stays the panel pass; the role says what is inside.
 */
class UserRoleCommand extends Command
{
    protected $signature = 'user:role {email} {role? : full_access or catalogue_only} {--revoke : Remove the role (no access to personal data)}';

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
            $user->role = null;
            $user->save();
            $this->info("Removed the role from {$user->email}.");

            return self::SUCCESS;
        }

        $role = UserRole::tryFrom((string) $this->argument('role'));

        if (! $role) {
            $allowed = implode(', ', array_column(UserRole::cases(), 'value'));
            $this->error("Unknown role [{$this->argument('role')}]. Use one of: {$allowed}, or --revoke.");

            return self::FAILURE;
        }

        $user->role = $role;
        $user->save();
        $this->info("Set role {$role->value} for {$user->email}.");

        return self::SUCCESS;
    }
}
