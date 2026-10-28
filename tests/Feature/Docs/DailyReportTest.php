<?php

namespace Tests\Feature\Docs;

use App\Support\Docs\DailyReport;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * P-510, docs/tasks/P-510-the-daily-report-and-its-instrument.md. The instrument prints numbers; the
 * reasoning is a person's. The one thing it must never do is print a ZERO where it has no instrument:
 * the run journal was born on 2026-10-12 (P-244) and the project on 2026-09-20, so for those 21 days
 * «0 прогонів» would be a lie about three weeks of work.
 *
 * The git parts run against a throwaway repository in the system's temp directory, never against ours
 * (P-229: a test writes nothing into the tree it measures).
 */
class DailyReportTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/daily-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function runs(array $rows): string
    {
        $path = $this->dir.'/runs.tsv';
        file_put_contents($path, implode("\n", array_map(fn (array $r): string => implode("\t", $r), $rows))."\n");

        return $path;
    }

    private function dates(array $rows): string
    {
        $path = $this->dir.'/DATES.tsv';
        file_put_contents($path, implode("\n", array_map(fn (array $r): string => implode("\t", $r), $rows))."\n");

        return $path;
    }

    /** A repository with one commit per named date; the dates are the author AND committer dates. */
    private function repository(array $commits): string
    {
        $root = $this->dir.'/repo';
        mkdir($root);
        $git = 'git -C '.escapeshellarg($root).' ';
        exec($git.'init -q -b main');
        exec($git.'config user.email t@example.com');
        exec($git.'config user.name Test');
        foreach ($commits as $index => [$date, $file, $subject]) {
            @mkdir(dirname($root.'/'.$file), 0o775, true);
            file_put_contents($root.'/'.$file, 'x'.$index);
            exec($git.'add -A');
            $when = escapeshellarg($date.'T12:00:00');
            exec('GIT_AUTHOR_DATE='.$when.' GIT_COMMITTER_DATE='.$when.' '.$git.'commit -q -m '.escapeshellarg($subject));
        }

        return $root;
    }

    public function test_a_day_before_the_journal_existed_says_so_in_words_and_never_prints_a_zero(): void
    {
        $runs = $this->runs([['2026-10-12T15:56:54', 'mandrivnyk_app_test_p244', 'mariadb-test', 6, 2694, 15043, 0, 152, 0, 'ok']]);

        $data = DailyReport::of('2026-09-25', $this->dir, $runs, $this->dates([]));
        $text = DailyReport::skeleton($data);

        $this->assertSame('none', $data['runs']['state']);
        $this->assertSame('2026-10-12', $data['runs']['since']);
        $this->assertStringContainsString('журналу прогонів тоді ще не існувало', $text);
        $this->assertStringContainsString('ПРИЛАДУ НЕМАЄ', $text);
        $this->assertStringNotContainsString('прогони збірки       0', $text, 'a zero here would claim a measurement that never happened');
        $this->assertDoesNotMatchRegularExpression('~прогони збірки\s+0~u', $text);
    }

    public function test_a_day_with_the_journal_prints_its_numbers_and_the_median_is_the_middle(): void
    {
        $runs = $this->runs([
            ['2026-10-12T10:00:00', 'p', 'mariadb-test', 6, 1, 1, 0, 100, 0, 'ok'],
            ['2026-10-20T10:00:00', 'p', 'mariadb-test', 6, 1, 1, 0, 10, 0, 'ok'],
            ['2026-10-20T11:00:00', 'p', 'mariadb-test', 6, 1, 1, 0, 30, 0, 'failed'],
            ['2026-10-20T12:00:00', 'p', 'mariadb-test', 6, 1, 1, 0, 50, 0, 'ok'],
            ['2026-10-21T10:00:00', 'p', 'mariadb-test', 6, 1, 1, 0, 999, 0, 'ok'],
        ]);

        $data = DailyReport::of('2026-10-20', $this->dir, $runs, $this->dates([]));

        $this->assertSame('known', $data['runs']['state']);
        $this->assertSame(3, $data['runs']['count'], 'only that day');
        $this->assertSame(30, $data['runs']['median'], 'the middle of 10, 30, 50 - counted by hand');
        $this->assertSame(1, $data['runs']['failed']);
        $this->assertStringContainsString('невдалих 1', DailyReport::skeleton($data));
    }

    public function test_a_day_with_the_journal_and_no_run_of_its_own_prints_a_true_zero(): void
    {
        $runs = $this->runs([['2026-10-12T10:00:00', 'p', 'mariadb-test', 6, 1, 1, 0, 100, 0, 'ok']]);

        $data = DailyReport::of('2026-10-13', $this->dir, $runs, $this->dates([]));

        $this->assertSame(['known', 0], [$data['runs']['state'], $data['runs']['count']], 'here a zero IS a statement');
        $this->assertStringNotContainsString('ПРИЛАДУ НЕМАЄ', DailyReport::skeleton($data));
    }

    public function test_without_a_journal_at_all_the_report_says_it_cannot_see_one(): void
    {
        $data = DailyReport::of('2026-10-20', $this->dir, $this->dir.'/nothing-here.tsv', $this->dates([]));

        $this->assertSame('unknown', $data['runs']['state']);
        $this->assertStringContainsString('журнал прогонів недоступний', DailyReport::skeleton($data));
    }

    public function test_a_reopened_card_is_counted_closed_once_on_the_day_of_its_first_closing(): void
    {
        // The dates file keeps the FIRST closing; P-474 is the card that made this a rule.
        $dates = $this->dates([
            ['P-474', '2026-10-24', '2026-10-25', '3', '1'],
            ['P-500', '2026-10-26', '2026-10-26', '1', '1'],
        ]);

        $first = DailyReport::of('2026-10-25', $this->dir, null, $dates);
        $later = DailyReport::of('2026-10-26', $this->dir, null, $dates);

        $this->assertSame(['P-474'], $first['cards_closed']);
        $this->assertSame(['P-500'], $later['cards_closed'], 'the reopened card does not close a second time');
        $this->assertSame(['P-500'], $later['cards_written']);
    }

    public function test_the_backfill_writes_days_with_commits_and_never_touches_a_file_that_exists(): void
    {
        $root = $this->repository([
            // Days the real repository cannot have a report for: this test now asserts that the
            // backfill wrote NOWHERE ELSE, and a date of our own history would make that assertion lie.
            ['2019-03-01', 'app/A.php', 'feat(a): one'],
            ['2019-03-02', 'docs/b.md', 'docs(b): two'],
        ]);
        $out = $root.'/docs/daily';
        mkdir($out, 0o775, true);
        file_put_contents($out.'/2019-03-01.md', 'written by hand');

        // P-529: --root. Without it this call backfilled the APPLICATION'S docs/daily - a test writing into
        // the working tree, which is what made the gate red on 28.10. Now the backfill really runs here, so
        // the second day is written by the command itself instead of by hand.
        Artisan::call('docs:day', [
            '--backfill' => true, '--root' => $root, '--out' => 'docs/daily', '--runs' => $this->dir.'/none.tsv',
        ]);

        $this->assertFileDoesNotExist(base_path('docs/daily/2019-03-02.md'), 'the backfill wrote inside --root and nowhere else');
        $this->assertSame('written by hand', file_get_contents($out.'/2019-03-01.md'), 'an existing report is never overwritten');
        $this->assertStringContainsString('2 березня 2019', file_get_contents($out.'/2019-03-02.md'));
        $this->assertSame(['2019-03-01', '2019-03-02'], DailyReport::daysWithCommits($root));
    }

    public function test_a_day_without_commits_gets_no_file(): void
    {
        $root = $this->repository([['2026-09-20', 'app/A.php', 'feat(a): one']]);

        $this->assertSame(0, DailyReport::of('2026-09-22', $root, null, null)['commits']);
        $this->assertNotContains('2026-09-22', DailyReport::daysWithCommits($root), 'the backfill walks only the days that have commits');
    }

    public function test_a_commit_counts_as_code_by_the_same_test_the_dates_script_makes(): void
    {
        $root = $this->repository([
            ['2026-09-20', 'app/A.php', 'feat(a): code'],
            ['2026-09-20', 'docs/tasks/P-1.md', 'docs(tasks): paper'],
            ['2026-09-20', 'CLAUDE.md', 'docs: the instruction'],
        ]);

        $data = DailyReport::of('2026-09-20', $root, null, null);

        $this->assertSame([3, 1, 2], [$data['commits'], $data['code'], $data['docs']], 'docs/, CLAUDE.md and .claude/ are not code');
    }

    public function test_every_card_named_in_a_generated_report_exists(): void
    {
        $missing = [];
        foreach ((array) glob(base_path('docs/daily/*.md')) as $path) {
            preg_match_all('~\b([A-Z]-\d{2,})\b~', (string) file_get_contents((string) $path), $m);
            foreach (array_unique($m[1]) as $id) {
                if (glob(base_path('docs/tasks/'.$id.'-*.md')) === []) {
                    $missing[] = basename((string) $path).': '.$id;
                }
            }
        }

        $this->assertSame([], $missing, 'rule 27 would redden on our own output');
    }
}
