<?php

namespace App\Console\Commands;

use App\Access\AccessRefused;
use App\Access\Actions\AccessGuard;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * P-07 / ADR 0018: the only way to grant or revoke admin panel access.
 * `is_staff` defaults to `false` and nothing else in the app sets it.
 */
class UserStaffCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'user:staff {email} {--revoke : Take admin panel access away instead of granting it}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Grant or revoke admin panel access (users.is_staff) for a user by email';

    public function handle(): int
    {
        $email = $this->argument('email');

        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("No user found with email [{$email}].");

            return self::FAILURE;
        }

        $revoke = (bool) $this->option('revoke');

        try {
            AccessGuard::keepingSomeoneInCharge(function () use ($user, $revoke) {
                $user->is_staff = ! $revoke;
                $user->save();
            }, $user);
        } catch (AccessRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($revoke) {
            $this->info("Revoked admin panel access from {$user->email}.");
        } else {
            $this->info("Granted admin panel access to {$user->email}.");
        }

        return self::SUCCESS;
    }
}
