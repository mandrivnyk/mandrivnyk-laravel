<?php

namespace Tests\Feature\Docs;

use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * docs/tasks/P-552. A stale schema dump breaks NOTHING: Laravel loads the file and runs the migrations that are
 * not in it, so the schema comes out right. What grows is time, and it grows in every one of the workers of
 * every run. Nobody notices a cost like that on a given day, so this is a guard that turns red, not a note
 * (the same stance as DevelopmentPageWeightTest, P-403). tests/Feature/Docs/SchemaDumpTest.php is a different
 * check - it guards the CONTENT of the dump (Ukrainian text, the seeded rows) - and is not touched here.
 *
 * Where the limit comes from (measured 2026-10-29, quiet container, scratch databases on mariadb-test):
 *   - one migrate:fresh, one process: 0.96 s on the current dump, 1.04 s on the dump of 2026-10-26 which
 *     lacks 9 of the 157 migrations (6 runs each) - about 9 ms per migration;
 *   - 24 migrate:fresh at once, the shape of a parallel run: 3.9 s and 4.9-5.2 s, two quiet pairs - about
 *     1.1 s for the same 9, so ~0.12 s PER MIGRATION on every run. MariaDB does not parallelise DDL, which
 *     is why 24 workers pay about 13 times what one does. This agrees with P-497 from the other end: 144
 *     migrations cost 18 s of the suite (107 s -> 89 s), 0.125 s each;
 *   - regenerating the dump costs 4.07 s ONCE (P-552, measured the same day), plus a commit.
 * So 10 migrations behind is ~1.2 s on every run, and the 4 s of regeneration pay back in about four runs;
 * the limit sits there. Three days of work leave about nine migrations behind (26 -> 29 Oct), so the guard
 * goes red about once in three or four days - an event, not noise.
 *
 * Do not raise the limit to turn this green, and do not move it into a setting: being red is its job. The fix
 * is `tools/schema-dump.sh` and committing database/schema/mariadb-schema.sql. It is NOT done automatically
 * in tools/verify.sh: that would rewrite a tracked 118 KB file under the run, which is what turned the
 * "tree" row red on 28.10.
 *
 * The counting is done by tools/schema-lag.sh, the same script that prints the line in tools/verify.sh.
 */
class SchemaDumpIsFreshTest extends TestCase
{
    private const LAG_LIMIT = 10;

    private ?string $fixture = null;

    protected function tearDown(): void
    {
        if ($this->fixture !== null) {
            foreach (glob($this->fixture.'/migrations/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->fixture.'/migrations');
            @unlink($this->fixture.'/dump.sql');
            @rmdir($this->fixture);
        }

        parent::tearDown();
    }

    /** @return array{0: int, 1: list<string>} the lag and the names of the missing migrations; fails when unreadable */
    private function lag(?string $dir = null, ?string $dump = null): array
    {
        $process = new Process(array_values(array_filter(['bash', base_path('tools/schema-lag.sh'), $dir, $dump], fn ($a) => $a !== null)), base_path());
        $process->run();
        $lines = array_values(array_filter(explode("\n", trim($process->getOutput())), fn ($l) => $l !== ''));

        $this->assertSame(0, $process->getExitCode(), 'tools/schema-lag.sh could not read the dump or the migrations: "unknown" must not pass as zero. '.$process->getErrorOutput());
        $this->assertMatchesRegularExpression('/^\d+$/', $lines[0] ?? '');

        return [(int) $lines[0], array_slice($lines, 1)];
    }

    private function assertWithinLimit(int $lag, array $missing): void
    {
        if ($lag > self::LAG_LIMIT) {
            $this->fail(sprintf(
                'Дамп схеми відстав на %d міграцій (межа %d, ~%.1f с на кожному прогоні тестів, P-552). Оновлення: '
                .'`tools/schema-dump.sh`, потім закомітити database/schema/mariadb-schema.sql (разова ціна ~4 с). '
                .'Межу не піднімати й не виносити в налаштування, щоб зеленіло (docs/tasks/P-552). Бракує: %s',
                $lag, self::LAG_LIMIT, $lag * 0.12, implode(', ', $missing)
            ));
        }
    }

    public function test_the_dump_is_not_further_behind_the_migrations_than_the_limit(): void
    {
        [$lag, $missing] = $this->lag();

        $this->assertWithinLimit($lag, $missing);
        $this->assertCount($lag, $missing, 'the number and the list of missing migrations must tell the same story');
    }

    public function test_the_count_includes_the_framework_migrations_and_does_not_confuse_a_missing_one_with_an_extra_one(): void
    {
        // A pattern on `20…` would skip the three `0001_01_01_…` names: the dump would look three shorter than
        // it is and the lag three larger. Here the dump holds exactly one `0001_` name and one `2026_` name.
        $this->fixture = sys_get_temp_dir().'/schema-lag-'.bin2hex(random_bytes(6));
        mkdir($this->fixture.'/migrations', 0777, true);
        foreach (['0001_01_01_000000_create_users_table', '0001_01_01_000001_create_cache_table', '2026_10_01_000001_a', '2026_10_01_000002_b'] as $name) {
            file_put_contents($this->fixture.'/migrations/'.$name.'.php', "<?php\n");
        }
        // the dump holds one name that the tree no longer has, which must NOT cancel the missing one
        file_put_contents($this->fixture.'/dump.sql', "CREATE TABLE `x` (`id` int);\n"
            ."INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (1,'0001_01_01_000000_create_users_table',1),\n"
            ."(2,'2026_10_01_000001_a',1),\n(3,'2026_09_01_000001_deleted_from_the_tree',1);\n");

        [$lag, $missing] = $this->lag($this->fixture.'/migrations', $this->fixture.'/dump.sql');

        $this->assertSame(2, $lag);
        $this->assertSame(['0001_01_01_000001_create_cache_table', '2026_10_01_000002_b'], $missing);
    }

    public function test_an_unreadable_dump_is_unknown_and_never_zero(): void
    {
        $process = new Process(['bash', base_path('tools/schema-lag.sh'), base_path('database/migrations'), '/nonexistent/dump.sql'], base_path());
        $process->run();

        $this->assertSame(2, $process->getExitCode());
        $this->assertSame('unknown', trim($process->getOutput()));
    }

    public function test_a_lag_over_the_limit_turns_the_guard_red_and_the_message_names_the_command_and_forbids_raising_the_limit(): void
    {
        try {
            $this->assertWithinLimit(self::LAG_LIMIT + 1, ['2026_10_29_000001_x']);
            $this->fail('the guard stayed green over the limit');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('tools/schema-dump.sh', $e->getMessage());
            $this->assertStringContainsString('закомітити database/schema/mariadb-schema.sql', $e->getMessage());
            $this->assertStringContainsString('Межу не піднімати', $e->getMessage());
        }

        $this->assertWithinLimit(self::LAG_LIMIT, []); // and exactly at the limit it is still green
    }
}
