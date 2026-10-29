<?php

namespace Tests;

use App\Models\User;
use App\Support\Leftovers\TestDatabasePlace;
use App\Support\Migrations\PendingMigrations;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Throwable;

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

        $this->startFromLivewiresCleanState();
        $this->moveOntoTheProcessDatabase();
        $this->warmThePendingMigrationsCheck();
    }

    /**
     * P-362: Livewire keeps "a component was rendered" and "the assets were printed" in static
     * properties, and statics outlive a test: every later test in the same process inherits them.
     * After any earlier test that rendered a component (Livewire::test(), a Filament page) the FIRST
     * storefront response carries Livewire's styles and script - with a session token inside - and
     * the second one, the flags now spent, does not. A byte-for-byte comparison of two renderings
     * then differs by the process and not by what it compares (P-351, P-359). Those flags are not
     * state a test should inherit, so every test starts from Livewire's own clean one. It sits in
     * setUp, after the application is built, and not in tearDown: setUp also covers a test that
     * follows one which failed or died before its teardown, and one that is not ours at all.
     * One place on purpose - a copy of this call in a single test is how the rule rots.
     */
    private function startFromLivewiresCleanState(): void
    {
        Livewire::flushState();
    }

    /**
     * P-209: the admin banner reads the list of waiting migrations once and caches it (a cold page
     * costs two queries more, a warm one none). The query-count tests compare a first page with a
     * second one and mean the steady state; without this the first of them always paid for the
     * filling of the cache and "does not grow with rows" failed by exactly that. Their assertions
     * are untouched; the cold cost has its own test (PendingMigrationsTest).
     */
    private function warmThePendingMigrationsCheck(): void
    {
        try {
            $this->app->make(PendingMigrations::class)->names();
        } catch (Throwable) {
            // a test that has no usable database yet has nothing to warm
        }
    }

    /**
     * P-248: a user's powers are read once per request (one query) and remembered on the instance.
     * The query-count tests compare a first render with a second one, or hold an absolute ceiling,
     * and mean the steady state; without this the user's first ability check always paid for the
     * reading and "does not grow with rows" failed by exactly that. Same device as P-209; their
     * assertions are untouched. The cost itself (one query per request) has its own test
     * (PowersDecideAccessTest).
     */
    public function actingAs(UserContract $user, $guard = null)
    {
        if ($user instanceof User) {
            try {
                $user->powers();
            } catch (Throwable) {
                // a test that has no usable database yet has nothing to warm
            }
        }

        return parent::actingAs($user, $guard);
    }

    /**
     * P-565: the guard stands where a test database is BORN. Under `--parallel` every process makes
     * `<DB_DATABASE>_test_<token>` on the host the connection looks at - Laravel's own hook for classes with a
     * database trait, {@see self::moveOntoTheProcessDatabase()} for the rest - and both run right after the
     * application is built (`callSetUpTestCaseCallbacks`), so this is the one place before either. A plain
     * `artisan test` creates nothing (it works in the shared `mandrivnyk_app_test`) and has no token: untouched.
     * `mariadb-test` always; `mariadb` only with TEST_DB_ON_WORKING_SERVER=yes (tools/test-parallel.sh sets it
     * for TEST_DB_HOST=mariadb); any other host never.
     */
    protected function refreshApplication()
    {
        parent::refreshApplication();

        if (ParallelTesting::token()) {
            $refusal = TestDatabasePlace::refusal((string) DB::getConfig('host'), (string) DB::getConfig('database'), getenv(TestDatabasePlace::OPT_IN) ?: null);
            if ($refusal !== null) {
                throw new \RuntimeException('REFUSED (P-565): '.$refusal);
            }
        }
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
