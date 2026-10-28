<?php

namespace Tests\Feature\Console;

use App\Support\Leftovers\LeftoverReport;
use App\Support\Leftovers\MariaDbTestDatabases;
use App\Support\Leftovers\RunEnvironment;
use App\Support\Leftovers\SystemRunEnvironment;
use App\Support\Leftovers\TestDatabaseCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * M-16. The tests of the refusals (shared database, patterns, process databases)
 * run on an in-memory catalogue: a test that proves "mandrivnyk_app_test cannot
 * be dropped" must not be able to drop it when the guard is broken on purpose.
 * Only the tests that need a real DROP create their own throw-away databases.
 */
class RunsLeftoversCommandTest extends TestCase
{
    private function fake(array $databases, string $current = 'mandrivnyk_app_test_connected'): FakeCatalog
    {
        $fake = new FakeCatalog($databases, $current);
        $this->app->instance(TestDatabaseCatalog::class, $fake);

        return $fake;
    }

    private function env(?array $processes = [], ?array $git = []): void
    {
        $this->app->instance(RunEnvironment::class, new FakeEnvironment($processes, $git));
    }

    private function shared(): array
    {
        return [
            'mandrivnyk_app_test' => '2026-10-08 10:00:00',
            'mandrivnyk_app_test_test_1' => '2026-10-08 10:00:00',
            'mandrivnyk_app_test_test_2' => '2026-10-08 10:00:00',
        ];
    }

    public function test_it_lists_prefixes_with_process_database_counts_and_last_change(): void
    {
        $this->fake($this->shared() + [
            'mandrivnyk_app_test_p1' => '2026-10-04 12:00:00',
            'mandrivnyk_app_test_p1_test_1' => '2026-10-04 12:30:00',
            'mandrivnyk_app_test_p1_test_2' => '2026-10-04 12:31:00',
            'mandrivnyk_app_test_p1_test_3' => null,
            'mandrivnyk_app_test_p2' => '2026-10-08 09:00:00',
            'mandrivnyk_app_test_orphan_test_1' => '2026-10-01 08:00:00',
        ]);
        $this->env();

        $this->artisan('runs:leftovers')
            ->expectsOutputToContain('Префіксів: 3; процесних баз під ними: 4; усього баз «mandrivnyk_app_test*»: 9.')
            ->expectsOutputToContain('2026-10-04 12:31:00')
            ->expectsOutputToContain('mandrivnyk_app_test_orphan')
            ->expectsOutputToContain('Спільна база збірки (не чіпається, її перестворює кожен прогін): 3 баз')
            ->assertSuccessful();
    }

    public function test_it_says_whether_a_test_run_is_in_progress_in_both_cases(): void
    {
        $this->fake($this->shared());

        $this->env(['1 10:00 php-fpm: master', '77 00:05 php artisan test --parallel --processes=4']);
        $this->artisan('runs:leftovers')->expectsOutputToContain('Іде прогін: 1 процес(ів)')->assertSuccessful();

        $this->env(['9 01:00 vendor/brianium/paratest/bin/paratest --processes=4']);
        $this->artisan('runs:leftovers')->expectsOutputToContain('Іде прогін: 1 процес(ів)')->assertSuccessful();

        $this->env(['1 10:00 php-fpm: master', '5 00:01 php artisan runs:leftovers', '6 00:01 php artisan queue:work']);
        $this->artisan('runs:leftovers')->expectsOutputToContain('контейнер тихий')->assertSuccessful();

        $this->env(null);
        $this->artisan('runs:leftovers')->expectsOutputToContain('Не вдалося виконати ps')->assertSuccessful();
    }

    public function test_it_shows_uncommitted_changes_and_migrations_apart(): void
    {
        $this->fake($this->shared());
        $this->env([], [
            [' M', 'app/Foo.php'],
            ['??', 'database/migrations/2026_10_08_000001_new_thing.php'],
            [' M', 'database/migrations/2026_10_01_000002_old_thing.php'],
        ]);

        $this->artisan('runs:leftovers')
            ->expectsOutputToContain('Незакомічених змін: 3 (з них міграцій: 2).')
            ->expectsOutputToContain('Незакомічені міграції')
            ->expectsOutputToContain('?? database/migrations/2026_10_08_000001_new_thing.php  (нова, не під git)')
            ->expectsOutputToContain(' M app/Foo.php')
            ->assertSuccessful();

        $this->env([], [[' M', 'app/Foo.php']]);
        $this->artisan('runs:leftovers')
            ->expectsOutputToContain('Незакомічених змін: 1 (з них міграцій: 0).')
            ->expectsOutputToContain('Незакомічених міграцій немає.')
            ->assertSuccessful();

        $this->env([], []);
        $this->artisan('runs:leftovers')->expectsOutputToContain('Незакомічених змін немає.')->assertSuccessful();

        $this->env([], null);
        $this->artisan('runs:leftovers')->expectsOutputToContain('git недоступний')->assertSuccessful();
    }

    public function test_it_states_what_it_cannot_do(): void
    {
        $this->fake($this->shared());
        $this->env();

        $this->artisan('runs:leftovers')
            ->expectsOutputToContain('СЛІДИ роботи, а не СТАН ВИКОНАВЦЯ')
            ->expectsOutputToContain('він живе в оболонці й не лишає ні файлу')
            ->assertSuccessful();
    }

    public function test_git_status_z_is_parsed_including_renames(): void
    {
        $z = " M app/A.php\0?? database/migrations/x.php\0R  new/name.php\0old/name.php\0A  b c.php\0";

        $this->assertSame(
            [[' M', 'app/A.php'], ['??', 'database/migrations/x.php'], ['R ', 'new/name.php'], ['A ', 'b c.php']],
            LeftoverReport::parseGitStatus($z),
        );
    }

    public function test_real_catalogue_sees_the_shared_database_and_the_real_git_works(): void
    {
        $names = array_keys((new MariaDbTestDatabases)->databases());
        $this->assertContains('mandrivnyk_app_test', $names);

        $this->assertIsArray((new SystemRunEnvironment)->gitStatus());
    }

    // ---- nothing is deleted by default -----------------------------------------------

    public function test_by_default_nothing_is_dropped(): void
    {
        $fake = $this->fake($this->shared() + ['mandrivnyk_app_test_p1' => null, 'mandrivnyk_app_test_p1_test_1' => null]);
        $this->env();

        $this->artisan('runs:leftovers')->assertSuccessful();

        $this->assertSame([], $fake->dropped);
        $this->assertCount(5, $fake->databases());
    }

    public function test_by_default_the_real_databases_are_all_still_there(): void
    {
        $prefix = $this->throwAway();
        $this->env();
        $before = $this->family($prefix);
        $this->assertCount(3, $before);

        $this->artisan('runs:leftovers')->assertSuccessful();

        $this->assertSame($before, $this->family($prefix));
        $this->assertContains('mandrivnyk_app_test', array_keys((new MariaDbTestDatabases)->databases()));
        $this->cleanUp($prefix);
    }

    public function test_drop_without_an_answer_or_with_no_drops_nothing(): void
    {
        $fake = $this->fake($this->shared() + ['mandrivnyk_app_test_p1' => null, 'mandrivnyk_app_test_p1_test_1' => null]);
        $this->env();

        $this->artisan('runs:leftovers', ['--drop' => 'mandrivnyk_app_test_p1'])
            ->expectsConfirmation('Видалити?', 'no')
            ->assertFailed();
        $this->assertSame([], $fake->dropped);
    }

    // ---- --drop: the named prefix and only it ---------------------------------------

    public function test_drop_removes_the_named_prefix_and_its_process_databases_only(): void
    {
        $fake = $this->fake($this->shared() + [
            'mandrivnyk_app_test_p1' => null,
            'mandrivnyk_app_test_p1_test_1' => null,
            'mandrivnyk_app_test_p1_test_2' => null,
            'mandrivnyk_app_test_p10' => null,
            'mandrivnyk_app_test_p10_test_1' => null,
            'mandrivnyk_app_test_p1_extra' => null,
        ]);
        $this->env();

        $this->artisan('runs:leftovers', ['--drop' => 'mandrivnyk_app_test_p1'])
            ->expectsConfirmation('Видалити?', 'yes')
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            ['mandrivnyk_app_test_p1', 'mandrivnyk_app_test_p1_test_1', 'mandrivnyk_app_test_p1_test_2'],
            $fake->dropped,
        );
    }

    public function test_drop_on_real_databases_takes_the_named_prefix_and_leaves_its_look_alikes(): void
    {
        $prefix = $this->throwAway();
        $decoy = $this->throwAway(); // different random suffix: a neighbour prefix
        $this->env();
        $lookAlike = $prefix.'x'; // starts with the named prefix, is not it
        DB::statement("create database `{$lookAlike}`");
        DB::statement("create database `{$lookAlike}_test_1`");

        $this->artisan('runs:leftovers', ['--drop' => $prefix, '--yes' => true])->assertSuccessful();

        $this->assertSame([], $this->family($prefix, exact: true));
        $this->assertCount(3, $this->family($decoy));
        $this->assertCount(2, $this->family($lookAlike));
        $this->assertContains('mandrivnyk_app_test', array_keys((new MariaDbTestDatabases)->databases()));

        $this->cleanUp($decoy);
        $this->cleanUp($lookAlike);
    }

    // ---- refusals --------------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function forbidden(): array
    {
        return [
            'the shared database' => ['mandrivnyk_app_test'],
            'a shared process database' => ['mandrivnyk_app_test_test_1'],
            'a shared process database, other number' => ['mandrivnyk_app_test_test_2'],
            'a process database of another prefix' => ['mandrivnyk_app_test_p1_test_1'],
            'a pattern with percent' => ['mandrivnyk_app_test_%'],
            'a glob' => ['mandrivnyk_app_test_p*'],
            'a name outside the family' => ['mandrivnyk'],
            'a name outside the family, similar start' => ['mandrivnyk_app_testing'],
            'a quote injection' => ['mandrivnyk_app_test_p1`; drop database `mandrivnyk_app_test'],
            'empty-looking prefix' => ['mandrivnyk_app_test_'],
            'a prefix that does not exist' => ['mandrivnyk_app_test_nothing_here'],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_drop_refuses_and_touches_nothing(string $name): void
    {
        $fake = $this->fake($this->shared() + [
            'mandrivnyk_app_test_p1' => null,
            'mandrivnyk_app_test_p1_test_1' => null,
        ]);
        $this->env();

        $this->artisan('runs:leftovers', ['--drop' => $name, '--yes' => true])
            ->expectsOutputToContain('Відмова')
            ->assertFailed();

        $this->assertSame([], $fake->dropped);
        $this->assertCount(5, $fake->databases());
    }

    public function test_drop_refuses_the_database_it_is_connected_to(): void
    {
        $fake = $this->fake($this->shared() + ['mandrivnyk_app_test_p1' => null, 'mandrivnyk_app_test_p1_test_1' => null], current: 'mandrivnyk_app_test_p1_test_1');
        $this->env();

        $this->artisan('runs:leftovers', ['--drop' => 'mandrivnyk_app_test_p1', '--yes' => true])
            ->expectsOutputToContain('підʼєднаний')
            ->assertFailed();
        $this->assertSame([], $fake->dropped);
    }

    public function test_age_is_never_a_reason_to_drop(): void
    {
        $fake = $this->fake($this->shared() + ['mandrivnyk_app_test_ancient' => '2020-01-01 00:00:00']);
        $this->env();

        $this->artisan('runs:leftovers')->assertSuccessful();
        $this->assertSame([], $fake->dropped);
    }

    public function test_the_command_is_not_part_of_docs_tasks_check(): void
    {
        $source = file_get_contents(base_path('app/Console/Commands/DocsTasksCheckCommand.php'));
        $this->assertStringNotContainsString('Leftover', $source);
        $this->assertStringNotContainsString('runs:leftovers', $source);

        $schedule = file_get_contents(base_path('routes/console.php'));
        $this->assertStringNotContainsString('leftovers', $schedule);
    }

    // ---- helpers for the tests that need real databases -------------------------------

    private function throwAway(): string
    {
        $prefix = 'mandrivnyk_app_test_m16t'.bin2hex(random_bytes(4));
        foreach ([$prefix, $prefix.'_test_1', $prefix.'_test_2'] as $name) {
            Schema::createDatabase($name);
        }

        return $prefix;
    }

    /** @return list<string> */
    private function family(string $prefix, bool $exact = false): array
    {
        $names = array_keys((new MariaDbTestDatabases)->databases());

        return array_values(array_filter($names, fn ($n) => $n === $prefix || preg_match('/^'.preg_quote($prefix, '/').'_test_\d+$/', $n)));
    }

    private function cleanUp(string $prefix): void
    {
        foreach ($this->family($prefix) as $name) {
            DB::statement("drop database `{$name}`");
        }
    }
}

class FakeCatalog implements TestDatabaseCatalog
{
    /** @var list<string> */
    public array $dropped = [];

    public function __construct(private array $dbs, private string $current) {}

    public function databases(): array
    {
        return $this->dbs;
    }

    public function now(): string
    {
        return '2026-10-08 12:00:00';
    }

    public function current(): string
    {
        return $this->current;
    }

    public function drop(string $name): void
    {
        $this->dropped[] = $name;
    }
}

class FakeEnvironment implements RunEnvironment
{
    public function __construct(private ?array $processes, private ?array $git) {}

    public function processes(): ?array
    {
        return $this->processes;
    }

    public function gitStatus(): ?array
    {
        return $this->git;
    }
}
