<?php

namespace Tests\Feature\Console;

use App\Support\Leftovers\LiveRunPrefixes;
use App\Support\Leftovers\RunEnvironment;
use App\Support\Leftovers\TestDatabaseCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P-253: `runs:leftovers --stale`. Every refusal runs on an in-memory catalogue, so a test that proves "the shared
 * database is not dropped" cannot drop it when the guard is broken on purpose.
 */
class StaleLeftoversTest extends TestCase
{
    private const NOW = '2026-10-12 12:00:00';

    private StaleCatalog $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.'.config('database.default').'.host' => 'mariadb-test']);
    }

    /** @param array<string, ?string> $databases */
    private function world(array $databases, string $current = 'mandrivnyk_app_test', ?array $live = [], ?array $ps = []): StaleCatalog
    {
        $this->catalog = new StaleCatalog($databases, $current);
        $this->app->instance(TestDatabaseCatalog::class, $this->catalog);
        $this->app->instance(RunEnvironment::class, new StaleEnvironment($ps));
        $this->app->instance(LiveRunPrefixes::class, new StaleLive($live));

        return $this->catalog;
    }

    private function family(string $prefix, string $changed, int $processes = 2): array
    {
        $out = [$prefix => $changed];
        for ($n = 1; $n <= $processes; $n++) {
            $out["{$prefix}_test_{$n}"] = $changed;
        }

        return $out;
    }

    private function shared(): array
    {
        return $this->family('mandrivnyk_app_test', '2020-01-01 00:00:00') + ['mandrivnyk_app_test_test_9' => '2020-01-01 00:00:00'];
    }

    public function test_by_default_it_prints_the_plan_and_drops_nothing(): void
    {
        $c = $this->world($this->shared() + $this->family('mandrivnyk_app_test_old', '2026-10-01 10:00:00'));

        $this->artisan('runs:leftovers', ['--stale' => true])
            ->expectsOutputToContain('До видалення: 1 префіксів, 3 баз.')
            ->expectsOutputToContain('Нічого не видалено')
            ->assertSuccessful();

        $this->assertSame([], $c->dropped);
    }

    public function test_apply_drops_the_old_prefix_with_its_process_databases_and_only_it(): void
    {
        $c = $this->world($this->shared()
            + $this->family('mandrivnyk_app_test_old', '2026-10-01 10:00:00')
            + $this->family('mandrivnyk_app_test_old2', '2026-10-02 10:00:00', 1));

        $this->artisan('runs:leftovers', ['--stale' => true, '--apply' => true])->assertSuccessful();

        $this->assertEqualsCanonicalizing([
            'mandrivnyk_app_test_old', 'mandrivnyk_app_test_old_test_1', 'mandrivnyk_app_test_old_test_2',
            'mandrivnyk_app_test_old2', 'mandrivnyk_app_test_old2_test_1',
        ], $c->dropped);
    }

    public function test_only_prefixes_older_than_the_named_age_are_taken(): void
    {
        $c = $this->world($this->shared()
            + $this->family('mandrivnyk_app_test_old', '2026-10-11 11:00:00')   // 25 h
            + $this->family('mandrivnyk_app_test_young', '2026-10-11 13:00:00')); // 23 h

        $this->artisan('runs:leftovers', ['--stale' => true, '--apply' => true])->assertSuccessful();
        $this->assertEqualsCanonicalizing(['mandrivnyk_app_test_old', 'mandrivnyk_app_test_old_test_1', 'mandrivnyk_app_test_old_test_2'], $c->dropped);

        $c->dropped = [];
        $this->artisan('runs:leftovers', ['--stale' => true, '--apply' => true, '--older-than' => '2'])->assertSuccessful();
        $this->assertCount(6, $c->dropped, 'with a 2-hour age both prefixes are old enough');
    }

    public function test_the_age_of_a_prefix_is_its_newest_database_not_its_oldest(): void
    {
        $c = $this->world($this->shared() + [
            'mandrivnyk_app_test_mixed' => '2026-10-01 10:00:00',
            'mandrivnyk_app_test_mixed_test_1' => '2026-10-12 11:00:00',
        ]);

        $this->artisan('runs:leftovers', ['--stale' => true, '--apply' => true])->assertSuccessful();

        $this->assertSame([], $c->dropped);
    }

    public function test_a_prefix_with_no_age_is_left_alone(): void
    {
        $c = $this->world($this->shared() + ['mandrivnyk_app_test_fresh' => null, 'mandrivnyk_app_test_fresh_test_1' => null]);

        $this->artisan('runs:leftovers', ['--stale' => true, '--apply' => true])
            ->expectsOutputToContain('вік невідомий')
            ->assertSuccessful();

        $this->assertSame([], $c->dropped);
    }

    public function test_the_shared_build_database_is_never_dropped_however_old(): void
    {
        $c = $this->world($this->shared() + $this->family('mandrivnyk_app_test_old', '2026-10-01 10:00:00'));

        $this->artisan('runs:leftovers', ['--stale' => true, '--apply' => true, '--older-than' => '1'])->assertSuccessful();

        foreach ($c->dropped as $name) {
            $this->assertNotSame('mandrivnyk_app_test', $name);
            $this->assertDoesNotMatchRegularExpression('/^mandrivnyk_app_test_test_\d+$/', $name);
        }
        $this->assertCount(3, $c->dropped);
    }

    public function test_the_prefix_a_running_test_stands_on_is_not_dropped(): void
    {
        $c = $this->world(
            $this->shared() + $this->family('mandrivnyk_app_test_busy', '2026-10-01 10:00:00') + $this->family('mandrivnyk_app_test_idle', '2026-10-01 10:00:00'),
            live: ['mandrivnyk_app_test_busy'],
            ps: ['77 00:05 php artisan test --parallel'],
        );

        $this->artisan('runs:leftovers', ['--stale' => true, '--apply' => true])
            ->expectsOutputToContain('лишається mandrivnyk_app_test_busy: під ним іде прогін')
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing(['mandrivnyk_app_test_idle', 'mandrivnyk_app_test_idle_test_1', 'mandrivnyk_app_test_idle_test_2'], $c->dropped);
    }

    public function test_when_the_prefix_of_a_running_test_cannot_be_read_nothing_is_dropped(): void
    {
        $c = $this->world($this->shared() + $this->family('mandrivnyk_app_test_old', '2026-10-01 10:00:00'), live: null, ps: ['77 00:05 php artisan test']);

        $this->artisan('runs:leftovers', ['--stale' => true, '--apply' => true])
            ->expectsOutputToContain('гуртом нічого не видаляється')
            ->assertFailed();

        $this->assertSame([], $c->dropped);
    }

    public function test_the_database_this_process_is_connected_to_is_not_dropped(): void
    {
        $c = $this->world($this->shared() + $this->family('mandrivnyk_app_test_old', '2026-10-01 10:00:00'), current: 'mandrivnyk_app_test_old');

        $this->artisan('runs:leftovers', ['--stale' => true, '--apply' => true])->assertSuccessful();

        $this->assertSame([], $c->dropped);
    }

    /** @return array<string, array{string, string}> */
    public static function wrongPlaces(): array
    {
        return [
            'the dev database on the disk server' => ['mariadb', 'mandrivnyk_app'],
            'a test database on a server that is not a test server' => ['legacy-db', 'mandrivnyk_app_test'],
            'the legacy database' => ['legacy-db', 'prokat'],
            'localhost' => ['127.0.0.1', 'mandrivnyk_app_test'],
        ];
    }

    #[DataProvider('wrongPlaces')]
    public function test_it_refuses_in_the_wrong_place_and_names_what_it_saw(string $host, string $database): void
    {
        config(['database.connections.'.config('database.default').'.host' => $host]);
        $c = $this->world($this->shared() + $this->family('mandrivnyk_app_test_old', '2026-10-01 10:00:00'), current: $database);

        foreach ([[], ['--apply' => true]] as $extra) {
            $code = \Illuminate\Support\Facades\Artisan::call('runs:leftovers', ['--stale' => true] + $extra);
            $out = \Illuminate\Support\Facades\Artisan::output();
            $this->assertSame(1, $code);
            $this->assertStringContainsString('Відмова', $out);
            $this->assertStringContainsString($host, $out);
            $this->assertStringContainsString($database, $out);
        }
        $this->assertSame([], $c->dropped);
    }

    public function test_the_two_test_servers_are_both_allowed(): void
    {
        foreach (['mariadb-test', 'mariadb'] as $host) {
            config(['database.connections.'.config('database.default').'.host' => $host]);
            $this->world($this->shared());
            $this->artisan('runs:leftovers', ['--stale' => true])->assertSuccessful();
        }
    }

    public function test_apply_without_stale_and_a_bad_age_are_refused(): void
    {
        $c = $this->world($this->shared() + $this->family('mandrivnyk_app_test_old', '2026-10-01 10:00:00'));

        $this->artisan('runs:leftovers', ['--apply' => true])->assertFailed();
        foreach (['0', '-3', 'abc', '1.5'] as $bad) {
            $this->artisan('runs:leftovers', ['--stale' => true, '--apply' => true, '--older-than' => $bad])->assertFailed();
        }
        $this->artisan('runs:leftovers', ['--stale' => true, '--drop' => 'mandrivnyk_app_test_old', '--apply' => true])->assertFailed();

        $this->assertSame([], $c->dropped);
    }
}

class StaleCatalog implements TestDatabaseCatalog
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
        return '2026-10-12 12:00:00';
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

class StaleEnvironment implements RunEnvironment
{
    public function __construct(private ?array $processes) {}

    public function processes(): ?array
    {
        return $this->processes;
    }

    public function gitStatus(): ?array
    {
        return [];
    }
}

class StaleLive implements LiveRunPrefixes
{
    public function __construct(private ?array $live) {}

    public function prefixes(array $psLines): ?array
    {
        return $this->live;
    }
}
