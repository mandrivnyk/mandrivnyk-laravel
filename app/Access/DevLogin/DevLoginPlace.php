<?php

namespace App\Access\DevLogin;

use App\Console\Commands\DevGuardedMigrateCommand;
use App\Modules\Rental\Console\Commands\RentalDemoStatesCommand;

/**
 * P-247: where a one-time login link may exist at all. It is a way into the admin without a password, so
 * the place is judged on TWO independent grounds and either one alone refuses (P-218: one sign will
 * sooner or later be mixed up, and then the other is all that is left):
 *
 *  1. the NAME of the database - dev matched exactly, test databases by prefix, as in
 *     {@see RentalDemoStatesCommand::mayRunOn()};
 *  2. the ENVIRONMENT - `local` (dev) or `testing`; `production`, `staging` and anything else is out.
 *
 * The route is registered only where both hold (routes/web.php), so elsewhere it does not exist;
 * the controller and the command ask again, which is the second line, not the first.
 * There is deliberately no flag that lifts either check.
 */
final class DevLoginPlace
{
    public const ENVIRONMENTS = ['local', 'testing'];

    public static function databaseAllowed(string $database): bool
    {
        return $database === RentalDemoStatesCommand::DEV_DATABASE
            || str_starts_with($database, DevGuardedMigrateCommand::TEST_PREFIX);
    }

    public static function environmentAllowed(string $environment): bool
    {
        return in_array($environment, self::ENVIRONMENTS, true);
    }

    /**
     * The reasons this place refuses, each in words naming what was seen; empty when it may.
     *
     * @return list<string>
     */
    public static function refusals(string $database, string $environment): array
    {
        $reasons = [];
        if (! self::databaseAllowed($database)) {
            $reasons[] = "база ({$database}) не dev і не тестова";
        }
        if (! self::environmentAllowed($environment)) {
            $reasons[] = "оточення ({$environment}) не local і не testing";
        }

        return $reasons;
    }

    /** The database the default connection points at, read from configuration (no connection is opened). */
    public static function configuredDatabase(): string
    {
        return (string) config('database.connections.'.config('database.default').'.database');
    }

    /** Whether the current process is a place where the link may exist. */
    public static function here(): bool
    {
        return self::refusals(self::configuredDatabase(), (string) app()->environment()) === [];
    }
}
