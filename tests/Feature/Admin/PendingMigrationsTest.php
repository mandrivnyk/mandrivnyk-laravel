<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Migrations\PendingMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-209: a migration that waits is said in words, in the admin and in `runs:leftovers`, and a
 * screen whose table is missing says so instead of showing a stack trace.
 *
 * A "pending" migration here is a no-op file in a throw-away directory outside the tree, added to
 * the migrator's paths; `migrate:status` and the banner see it through the same paths. Nothing is
 * written into database/migrations.
 */
class PendingMigrationsTest extends TestCase
{
    use RefreshDatabase;

    private const LOST_DEMAND_FILE = '2026_10_10_000002_create_rental_lost_demand';

    private const PROBE = '2099_01_01_000000_p209_probe';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            @unlink($this->dir.'/'.self::PROBE.'.php');
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function addPendingMigration(): void
    {
        $this->dir = sys_get_temp_dir().'/p209-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir.'/'.self::PROBE.'.php',
            '<?php use Illuminate\Database\Migrations\Migration; return new class extends Migration { public function up(): void {} public function down(): void {} };');
        $this->app->make('migrator')->path($this->dir);
    }

    private function openAdmin(): string
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $response = $this->get('/admin');
        $response->assertOk();

        return $response->getContent();
    }

    /** @return list<string> */
    private function pendingAccordingToMigrateStatus(): array
    {
        Artisan::call('migrate:status', ['--pending' => true]);
        preg_match_all('/^\s*(\d{4}_\d{2}_\d{2}_\d{6}_\S+)\s+\.*\s*Pending/m', Artisan::output(), $m);

        return $m[1];
    }

    public function test_nothing_is_shown_when_nothing_waits(): void
    {
        $this->assertSame([], $this->pendingAccordingToMigrateStatus());

        $this->assertStringNotContainsString('data-pending-migrations', $this->openAdmin());
    }

    public function test_a_waiting_migration_is_said_in_words_on_a_real_admin_page(): void
    {
        $this->openAdmin();   // the answer "nothing waits" is cached now: a new file must still be seen
        $this->addPendingMigration();

        $html = $this->openAdmin();

        $this->assertStringContainsString('Ненакочених міграцій: 1.', $html);
        $this->assertStringContainsString(self::PROBE, $html);
    }

    public function test_the_banner_is_for_those_who_can_act_on_it(): void
    {
        $this->addPendingMigration();
        $this->actingAs(User::factory()->staff()->create());

        $response = $this->get('/admin');
        $response->assertOk();
        $this->assertStringNotContainsString('data-pending-migrations', $response->getContent());
    }

    public function test_the_names_are_those_of_migrate_status(): void
    {
        $this->addPendingMigration();

        $this->assertSame([self::PROBE], $this->pendingAccordingToMigrateStatus());
        $this->assertSame($this->pendingAccordingToMigrateStatus(), app(PendingMigrations::class)->names());
    }

    public function test_the_names_follow_migrate_status_when_a_real_one_is_missing_too(): void
    {
        $this->addPendingMigration();
        DB::table('migrations')->where('migration', self::LOST_DEMAND_FILE)->delete();

        $status = $this->pendingAccordingToMigrateStatus();
        sort($status);
        $this->assertSame([self::LOST_DEMAND_FILE, self::PROBE], $status);
        $this->assertSame($status, app(PendingMigrations::class)->fresh());
        app(PendingMigrations::class)->forget();
        $this->assertSame($status, app(PendingMigrations::class)->names());
    }

    public function test_the_banner_goes_when_the_migration_is_run_and_the_cache_does_not_outlive_it(): void
    {
        $this->addPendingMigration();
        $this->assertStringContainsString('Ненакочених міграцій: 1.', $this->openAdmin());   // cached now

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $this->assertStringNotContainsString('data-pending-migrations', $this->get('/admin')->getContent());
    }

    public function test_a_warm_page_costs_no_more_queries_than_a_page_without_the_check(): void
    {
        $user = User::factory()->fullAccess()->create();
        $this->actingAs($user);
        $this->get('/admin')->assertOk();   // settle one-off work

        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/admin')->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $warm = $count();
        $this->app->instance(PendingMigrations::class, new class extends PendingMigrations
        {
            public function __construct() {}

            public function names(): array
            {
                return [];
            }
        });
        $without = $count();

        $this->assertSame($without, $warm, "warm page: {$warm} queries, without the check: {$without}");

        $this->app->forgetInstance(PendingMigrations::class);
        $this->app->forgetInstance('migrator');
        app(PendingMigrations::class)->forget();
        $cold = $count();
        fwrite(STDERR, "\nP-209 queries on /admin: without the check {$without}, warm {$warm}, cold {$cold}\n");
        $this->assertGreaterThanOrEqual($warm, $cold);
    }

    public function test_runs_leftovers_names_the_waiting_migrations(): void
    {
        $this->artisan('runs:leftovers')->expectsOutputToContain('Ненакочених міграцій немає.')->assertSuccessful();

        $this->addPendingMigration();

        $this->artisan('runs:leftovers')
            ->expectsOutputToContain('Ненакочених міграцій: 1.')
            ->expectsOutputToContain(self::PROBE)
            ->assertSuccessful();
    }

    /**
     * P-379: rows of `migrations` with no file. In a test database the migrations build the schema,
     * so the honest answer there is always zero; the test therefore seeds a row and proves the
     * mechanism, the state of the real database is read by `runs:leftovers`.
     */
    public function test_a_row_with_no_file_is_counted_and_a_clean_database_says_zero(): void
    {
        $this->assertSame([], app(PendingMigrations::class)->orphans());
        $this->artisan('runs:leftovers')
            ->expectsOutputToContain('Рядків migrations без файла: 0. Файлів, не накочених: 0.')
            ->assertSuccessful();

        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_p379_no_such_file', 'batch' => 1]);

        $this->assertSame(['2099_01_01_000000_p379_no_such_file'], app(PendingMigrations::class)->orphans());
        $this->artisan('runs:leftovers')
            ->expectsOutputToContain('Рядків migrations без файла: 1. Файлів, не накочених: 0.')
            ->expectsOutputToContain('2099_01_01_000000_p379_no_such_file')
            ->assertSuccessful();
    }

    public function test_both_counts_are_independent_and_the_banner_cache_ignores_orphans(): void
    {
        $this->openAdmin();   // warm cache: "nothing waits"
        DB::table('migrations')->insert(['migration' => '2099_01_01_000000_p379_no_such_file', 'batch' => 1]);
        DB::table('migrations')->where('migration', self::LOST_DEMAND_FILE)->delete();

        $this->assertSame([self::LOST_DEMAND_FILE], app(PendingMigrations::class)->fresh());
        $this->assertSame(['2099_01_01_000000_p379_no_such_file'], app(PendingMigrations::class)->orphans());
        $this->artisan('runs:leftovers')
            ->expectsOutputToContain('Рядків migrations без файла: 1. Файлів, не накочених: 1.')
            ->assertSuccessful();
    }
}
