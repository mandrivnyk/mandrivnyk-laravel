<?php

namespace Tests\Feature\Docs;

use App\Support\Docs\Finding;
use App\Support\Docs\TaskChecker;
use App\Support\Docs\TaskCorpus;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * docs/tasks/P-378. REPORT.md is written by `docs:tasks:report --out` and stands in NOT_CARDS, so no
 * check read it: on 2026-10-19 it said 64 cards for nineteen days while the command said 414.
 * Rule 30 compares the number on the line `Прочитано карток: N.` with the number of cards read.
 * The fixture `valid` holds 4 cards.
 */
class ReportOnDiskIsFreshTest extends TestCase
{
    private const VALID = __DIR__.'/../../Fixtures/Docs/valid';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/docs-report-fresh-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        foreach (glob(self::VALID.'/*') as $file) {
            copy($file, $this->dir.'/'.basename($file));
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);

        parent::tearDown();
    }

    /** @return array{0: int, 1: string} */
    private function check(): array
    {
        $code = Artisan::call('docs:tasks:check', ['--path' => $this->dir]);

        return [$code, Artisan::output()];
    }

    public function test_a_report_with_the_number_of_cards_read_passes(): void
    {
        file_put_contents($this->dir.'/REPORT.md', "# Звіт про стан робіт\n\nПрочитано карток: 4.\n");

        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('(блокувальне): 0', explode("\n", strstr($out, '[30]'))[0]);
    }

    public function test_a_report_with_another_number_is_blocking_and_names_both_numbers_and_the_line(): void
    {
        file_put_contents($this->dir.'/REPORT.md', "# Звіт про стан робіт\n\nПрочитано карток: 3.\n");

        [$code, $out] = $this->check();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('REPORT.md:3', $out);
        $this->assertStringContainsString('the report says 3 cards read, the cards on disk are 4', $out);
        $this->assertStringContainsString('блокувальних розбіжностей 1', $out);
    }

    public function test_a_report_whose_number_line_is_gone_is_blocking_not_silently_fresh(): void
    {
        file_put_contents($this->dir.'/REPORT.md', "# Звіт про стан робіт\n\nпорожньо\n");

        [$code, $out] = $this->check();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('no line `Прочитано карток: N.`', $out);
    }

    public function test_a_directory_without_a_report_is_not_a_failure(): void
    {
        [$code, $out] = $this->check();

        $this->assertSame(0, $code, $out);
    }

    public function test_the_report_does_not_list_its_own_staleness(): void
    {
        file_put_contents($this->dir.'/REPORT.md', "Прочитано карток: 1.\n");
        Artisan::call('docs:tasks:report', ['--path' => $this->dir, '--today' => '2026-10-07']);
        $stale = Artisan::output();
        unlink($this->dir.'/REPORT.md');
        Artisan::call('docs:tasks:report', ['--path' => $this->dir, '--today' => '2026-10-07']);

        $this->assertSame(Artisan::output(), $stale, 'the report reads the same cards whatever file stands in REPORT.md');
    }

    public function test_the_real_report_on_disk_says_the_number_the_command_gives(): void
    {
        $findings = (new TaskChecker(null, null, true))->check(TaskCorpus::load(base_path('docs/tasks')));

        $this->assertSame([], array_map(fn (Finding $f) => $f->location().' '.$f->message, array_values(array_filter($findings, fn (Finding $f) => $f->rule === '30'))));
        $this->assertMatchesRegularExpression('/^Прочитано карток: \d+\.$/m', (string) file_get_contents(base_path('docs/tasks/REPORT.md')), 'the rule reads this line: a file without it would be blocking');
    }
}
