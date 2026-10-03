<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Schema;

/**
 * P-73: under `artisan test --parallel` every worker process has its own
 * database, `<DB_DATABASE>_test_<token>`.
 *
 * Laravel switches a test onto that database only when the test class uses
 * one of its database traits (`RefreshDatabase` and friends). About forty
 * files here use none: they manage their own rows, and the migration-rollback
 * files mutate the schema. Left alone those would all run against the single
 * `mandrivnyk_app_test`, shared by every worker, and one worker would drop a
 * column while another leans on it. So this class moves them onto the same
 * per-process database, creating and migrating it once per process.
 *
 * Without `--parallel` there is no token and nothing here does anything: the
 * serial run still uses `mandrivnyk_app_test` as before.
 */
abstract class TestCase extends BaseTestCase
{
    private static ?string $processDatabaseMigrated = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->moveOntoTheProcessDatabase();
    }

    private function moveOntoTheProcessDatabase(): void
    {
        $token = ParallelTesting::token();

        if (! $token) {
            return;
        }

        $connection = config('database.default');
        $current = DB::getConfig('database');

        // A test class with a database trait was already switched by Laravel.
        if (str_ends_with($current, "_test_{$token}")) {
            return;
        }

        $database = "{$current}_test_{$token}";

        $exists = DB::table('information_schema.schemata')->where('schema_name', $database)->exists();

        if (! $exists) {
            Schema::createDatabase($database);
        }

        DB::purge();
        config(["database.connections.{$connection}.database" => $database]);

        if (self::$processDatabaseMigrated !== $database) {
            Artisan::call('migrate', ['--force' => true]);
            self::$processDatabaseMigrated = $database;
        }
    }
}
