<?php

namespace Tests\Feature\Legacy;

use App\Modules\Legacy\LegacyDbOrigin;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * P-410 (asked by P-386): the load leaves a trace, the trace is read where it is used, and with no trace the
 * origin is called unknown. The loader runs against a temporary directory with a stand-in importer: the real
 * legacy database is never touched.
 */
class LegacyDbLoadTraceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/p410-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/dumps', 0777, true);
        file_put_contents($this->dir.'/dumps/prokat.sql', "INSERT INTO shop_contact VALUES ('Іваненко Петро','+380501234567');\n");
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/dumps/*') ?: []);
        @unlink($this->dir.'/trace.jsonl');
        @rmdir($this->dir.'/dumps');
        @rmdir($this->dir);
        putenv('LEGACY_DB_ORIGIN_FILE');
        parent::tearDown();
    }

    private function load(string $importer, string $name = 'prokat.sql'): ProcessResult
    {
        return Process::env([
            'LEGACY_DUMPS_DIR' => $this->dir.'/dumps',
            'LEGACY_TRACE_FILE' => $this->dir.'/trace.jsonl',
            'LEGACY_IMPORT_CMD' => $importer,
        ])->run(['bash', base_path('tools/legacy-db-load.sh'), 'prokat', $name]);
    }

    public function test_a_load_leaves_when_which_file_size_and_checksum(): void
    {
        $result = $this->load('true');
        $this->assertTrue($result->successful(), $result->errorOutput());

        $file = $this->dir.'/dumps/prokat.sql';
        $row = json_decode(trim((string) file_get_contents($this->dir.'/trace.jsonl')), true);

        $this->assertSame('prokat', $row['database']);
        $this->assertSame('prokat.sql', $row['file']);
        $this->assertSame(filesize($file), $row['size']);
        $this->assertSame(hash_file('sha256', $file), $row['sha256']);
        $this->assertEqualsWithDelta(time(), strtotime($row['loaded_at']), 5);
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', filemtime($file)), $row['file_mtime']);
    }

    public function test_the_trace_holds_nothing_of_the_data_and_no_path(): void
    {
        $this->load('true');
        $trace = (string) file_get_contents($this->dir.'/trace.jsonl');

        $this->assertStringNotContainsString('Іваненко', $trace);
        $this->assertStringNotContainsString('380501234567', $trace);
        $this->assertStringNotContainsString($this->dir, $trace);
        $this->assertSame(
            ['database', 'file', 'file_mtime', 'loaded_at', 'sha256', 'size'],
            collect(array_keys(json_decode($trace, true)))->sort()->values()->all(),
        );
    }

    public function test_a_failed_import_writes_no_trace(): void
    {
        $result = $this->load('false');

        $this->assertFalse($result->successful());
        $this->assertFileDoesNotExist($this->dir.'/trace.jsonl');
    }

    public function test_a_dump_is_named_not_pathed(): void
    {
        $this->assertFalse($this->load('true', '../x.sql')->successful());
        $this->assertFileDoesNotExist($this->dir.'/trace.jsonl');
    }

    public function test_the_reader_quotes_the_load_in_one_line(): void
    {
        $this->load('true');
        $lines = LegacyDbOrigin::lines($this->dir.'/trace.jsonl');
        $row = LegacyDbOrigin::loads($this->dir.'/trace.jsonl')['prokat'];

        $this->assertCount(1, $lines);
        $this->assertStringContainsString('Копія бази легасі prokat — з файлу prokat.sql', $lines[0]);
        $this->assertStringContainsString(substr($row['sha256'], 0, 12), $lines[0]);
        $this->assertStringContainsString('завантажена '.str_replace('T', ' ', rtrim($row['loaded_at'], 'Z')).' UTC', $lines[0]);
    }

    public function test_a_second_load_replaces_the_first_in_the_reading(): void
    {
        $this->load('true');
        file_put_contents($this->dir.'/dumps/prokat.sql', "other\n");
        $this->load('true');

        $this->assertCount(2, file($this->dir.'/trace.jsonl'));
        $this->assertSame(hash_file('sha256', $this->dir.'/dumps/prokat.sql'), LegacyDbOrigin::loads($this->dir.'/trace.jsonl')['prokat']['sha256']);
    }

    public function test_without_a_trace_the_origin_is_called_unknown_with_the_floor_from_the_data(): void
    {
        $lines = LegacyDbOrigin::lines($this->dir.'/no-such-trace.jsonl');

        $this->assertSame([
            'Копія бази легасі — походження невідоме: завантажена до того, як ми почали це записувати; '
            .'не старіша за 2026-10-17 18:11 UTC за рядком у даних (P-386, P-410)',
        ], $lines);
    }

    public function test_the_command_prints_what_the_reader_returns(): void
    {
        putenv('LEGACY_DB_ORIGIN_FILE='.$this->dir.'/trace.jsonl');
        $this->artisan('legacy:db:origin')->expectsOutputToContain('походження невідоме')->assertSuccessful();

        $this->load('true');
        $this->artisan('legacy:db:origin')->expectsOutputToContain('з файлу prokat.sql')->assertSuccessful();
    }
}
