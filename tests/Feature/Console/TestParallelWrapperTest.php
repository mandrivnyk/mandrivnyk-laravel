<?php

namespace Tests\Feature\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P-253: tools/test-parallel.sh cleans up after a CLEAN run and only then. `docker` is replaced by a script that
 * records what it was asked; the real wrapper runs against it. A clean run is followed by a drop of its own
 * prefix; a failed or killed run is not.
 */
class TestParallelWrapperTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/p253-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/bin', 0777, true);
        file_put_contents($this->dir.'/bin/docker', <<<'SH'
#!/usr/bin/env bash
echo "$*" >> "$FAKE_LOG"
case "$*" in
  "compose ps"*) echo "mariadb-test running" ;;
  *tools/test-databases.php*) exit 0 ;;
  *"artisan test"*)
    if [[ "$FAKE_CODE" == 0 ]]; then echo "OK (3 tests, 5 assertions)"; else echo "Tests: 3, Assertions: 5, Failures: 1"; fi
    exit "$FAKE_CODE" ;;
  *runs:leftovers*) exit 0 ;;
esac
SH);
        chmod($this->dir.'/bin/docker', 0755);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/{bin/*,*}', GLOB_BRACE) ?: [] as $f) {
            @is_file($f) ? unlink($f) : null;
        }
        @rmdir($this->dir.'/bin');
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function run_(string $code, array $env = []): string
    {
        $p = new Process(['bash', base_path('tools/test-parallel.sh'), 'mandrivnyk_app_test_p253x'], base_path(), $env + [
            'PATH' => $this->dir.'/bin:'.getenv('PATH'),
            'FAKE_LOG' => $this->dir.'/calls.log',
            'FAKE_CODE' => $code,
            'TEST_RUN_LOG' => $this->dir.'/runs.log',
        ]);
        $p->run();

        return (string) @file_get_contents($this->dir.'/calls.log');
    }

    public function test_a_clean_run_drops_the_databases_of_its_own_prefix_through_the_shared_connection(): void
    {
        $calls = $this->run_('0');

        $this->assertStringContainsString('runs:leftovers --drop=mandrivnyk_app_test_p253x --yes', $calls);
        $this->assertStringContainsString('DB_DATABASE=mandrivnyk_app_test ', $calls, 'not connected to the prefix being dropped');
        $this->assertLessThan(strpos($calls, 'runs:leftovers'), strpos($calls, 'artisan test'), 'after the run, not before');
    }

    /** @return array<string, array{string}> */
    public static function runsThatDidNotFinishClean(): array
    {
        return ['tests failed' => ['1'], 'killed by the ceiling' => ['124'], 'crashed' => ['255']];
    }

    #[DataProvider('runsThatDidNotFinishClean')]
    public function test_a_run_that_did_not_finish_clean_keeps_its_databases(string $code): void
    {
        $calls = $this->run_($code);

        $this->assertStringContainsString('artisan test', $calls);
        $this->assertStringNotContainsString('runs:leftovers', $calls);
    }

    public function test_the_default_host_does_not_say_the_working_server_is_on_purpose(): void
    {
        $calls = $this->run_('0');

        $this->assertStringContainsString('DB_HOST=mariadb-test', $calls);
        $this->assertStringNotContainsString('TEST_DB_ON_WORKING_SERVER', $calls);
    }

    public function test_choosing_the_working_server_by_name_still_works_and_says_so_to_the_script(): void
    {
        $calls = $this->run_('0', ['TEST_DB_HOST' => 'mariadb']);

        $this->assertMatchesRegularExpression('~-e DB_HOST=mariadb -e TEST_DB_ON_WORKING_SERVER=yes app php tools/test-databases\.php~', $calls);
    }
}
