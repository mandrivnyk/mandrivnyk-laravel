<?php

namespace Tests\Feature\Console;

use App\Support\Leftovers\SweepPlace;
use App\Support\Leftovers\TestDatabasePlace;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P-565: a test database is not created on the working server by forgetting the host. The refusal names
 * BOTH the database and the server; the deliberate path (TEST_DB_HOST=mariadb) stays, but must say so.
 */
class TestDatabasePlaceTest extends TestCase
{
    public function test_the_test_server_is_allowed_without_a_word(): void
    {
        $this->assertNull(TestDatabasePlace::refusal('mariadb-test', 'mandrivnyk_app_test_x', null));
    }

    public function test_the_working_server_is_refused_and_the_refusal_names_the_database_and_the_server(): void
    {
        $text = TestDatabasePlace::refusal('mariadb', 'mandrivnyk_app_test_diag', null);

        $this->assertNotNull($text);
        $this->assertStringContainsString('mandrivnyk_app_test_diag', $text);
        $this->assertStringContainsString("'mariadb'", $text);
        $this->assertStringContainsString('TEST_DB_HOST=mariadb', $text, 'the refusal says how to choose it on purpose');
    }

    public function test_the_working_server_is_possible_only_when_it_is_said_in_a_word(): void
    {
        $this->assertNull(TestDatabasePlace::refusal('mariadb', 'mandrivnyk_app_test_x', 'yes'));
        $this->assertNotNull(TestDatabasePlace::refusal('mariadb', 'mandrivnyk_app_test_x', '1'), 'only the word «yes»');
        $this->assertNotNull(TestDatabasePlace::refusal('mariadb', 'mandrivnyk_app_test_x', ''));
    }

    public function test_no_word_opens_any_other_host(): void
    {
        $this->assertNotNull(TestDatabasePlace::refusal('legacy-db', 'mandrivnyk_app_test_x', 'yes'));
        $this->assertNotNull(TestDatabasePlace::refusal('127.0.0.1', 'mandrivnyk_app_test_x', 'yes'));
    }

    public function test_the_script_itself_refuses_a_right_name_on_the_working_server(): void
    {
        $p = new Process([PHP_BINARY, base_path('tools/test-databases.php'), '--check', '1'], base_path(), [
            'DB_DATABASE' => 'mandrivnyk_app_test_p565refused',
            'DB_HOST' => 'mariadb',
            'TEST_DB_ON_WORKING_SERVER' => '',
        ]);
        $p->run();

        $this->assertSame(2, $p->getExitCode(), $p->getErrorOutput().$p->getOutput());
        $this->assertStringContainsString('REFUSED', $p->getErrorOutput());
        $this->assertStringContainsString('mandrivnyk_app_test_p565refused', $p->getErrorOutput());
        $this->assertStringContainsString("'mariadb'", $p->getErrorOutput());
    }

    public function test_the_sweep_is_not_loosened_by_this(): void
    {
        $this->assertSame(['mariadb-test', 'mariadb'], SweepPlace::TEST_SERVERS);
        $this->assertNotNull(SweepPlace::refusal('legacy-db', 'mandrivnyk_app_test'));
    }

    public function test_a_parallel_run_is_refused_where_the_database_is_born_and_the_refusal_is_readable(): void
    {
        // 127.0.0.1 is neither test server: refused for good, and were the guard missing the run would only fail to connect.
        $p = new Process([PHP_BINARY, 'artisan', 'test', '--parallel', '--processes=1', '--filter=SchemaDumpIsFresh'], base_path(), [
            'DB_DATABASE' => 'mandrivnyk_app_test_p565guard',
            'DB_HOST' => '127.0.0.1',
            'TEST_DB_ON_WORKING_SERVER' => 'yes',
        ]);
        $p->run();
        $out = preg_replace('~\x1b\[[0-9;]*m~', '', $p->getOutput().$p->getErrorOutput());

        $this->assertStringContainsString('REFUSED (P-565)', $out);
        $this->assertStringContainsString('mandrivnyk_app_test_p565guard', $out);
        $this->assertStringContainsString("'127.0.0.1'", $out);
    }
}
