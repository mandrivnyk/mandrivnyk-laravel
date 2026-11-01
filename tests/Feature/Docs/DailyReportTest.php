<?php

namespace Tests\Feature\Docs;

use App\Modules\Rental\ShopTime;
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

    /**
     * P-587: the journal's UPPER edge. The export the container reads is a copy of a journal that lives outside
     * it, and on 2026-11-01 that copy had been frozen since 10-29 - so the report said «прогони збірки 0» for a
     * day with 33 runs in the real journal. A file written three days ago is not evidence about today.
     */
    public function test_an_export_older_than_the_day_asked_for_says_so_instead_of_printing_zero(): void
    {
        $runs = $this->runs([['2026-10-12T10:00:00', 'p', 'mariadb-test', 6, 1, 1, 0, 100, 0, 'ok']]);
        touch($runs, strtotime('2026-10-29 08:49:00'));
        clearstatcache();

        $data = DailyReport::of('2026-11-01', $this->dir, $runs, $this->dates([]));
        $text = DailyReport::skeleton($data);

        $this->assertSame('stale', $data['runs']['state']);
        $this->assertStringContainsString('журнал прогонів відстав', $text);
        $this->assertStringContainsString('29.10.2026', $text, 'and names the day the copy really knows about');
        $this->assertStringContainsString('це не нуль', $text);
        $this->assertDoesNotMatchRegularExpression('~прогони збірки\s+0~u', $text, 'a stale copy must not read as a zero');
    }

    /**
     * And the other half of the same rule: a copy written TODAY that holds no run of today is evidence - the day
     * really was quiet, and that zero is a statement. Telling the two apart is what the file's own date does; the
     * last row cannot, because a quiet day leaves no row either.
     */
    public function test_a_fresh_export_with_no_run_today_still_prints_a_true_zero(): void
    {
        $today = ShopTime::dateString();
        $runs = $this->runs([['2026-10-12T10:00:00', 'p', 'mariadb-test', 6, 1, 1, 0, 100, 0, 'ok']]);
        clearstatcache();

        $data = DailyReport::of($today, $this->dir, $runs, $this->dates([]));

        $this->assertSame(['known', 0], [$data['runs']['state'], $data['runs']['count']], 'the copy is of today: its silence is an answer');
        $this->assertStringNotContainsString('відстав', DailyReport::skeleton($data));
    }

    /** The copy is refreshed by the runs themselves, so it cannot go stale by being forgotten (P-587). */
    public function test_both_writers_of_the_journal_leave_the_copy_the_container_reads(): void
    {
        foreach (['tools/test-parallel.sh', 'tools/verify.sh'] as $script) {
            $this->assertStringContainsString(
                'storage/app/test-runs.tsv',
                (string) file_get_contents(base_path($script)),
                $script.': a journal nobody exports is a journal the screen cannot read',
            );
        }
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

    /**
     * Runs the REAL host script against a throwaway trace of the backup disk and returns the state file's path (P-559,
     * repointed by P-572). It is the script that decides what the container will be told, so the tests ask the script,
     * not a hand-written state line.
     *
     * @param  list<string>  $trace  the lines tools/backup-disk.sh and tools/backup-restore-check.sh append
     */
    private function askTheHost(array $trace): string
    {
        $disk = $this->dir.'/backup-disk-state.tsv';
        file_put_contents($disk, $trace === [] ? '' : implode("\n", $trace)."\n");
        $state = $this->dir.'/backup-state.tsv';
        exec('BACKUP_DISK_STATE_FILE='.escapeshellarg($disk).' BACKUP_STATE_FILE='.escapeshellarg($state).' '.escapeshellarg(base_path('tools/backup-state.sh')).' 2>&1', $out, $code);
        $this->assertFileExists($state, 'the script wrote nothing: '.implode("\n", $out));

        return $state;
    }

    /** One line of the disk's trace, exactly as the two scripts write it. */
    private function stamp(string $kind, string $when, string $set): string
    {
        return (new \DateTimeImmutable($when))->format('c')."\t".$kind."\tdb/".$set;
    }

    private function today(): string
    {
        return ShopTime::dateString();
    }

    public function test_a_disk_that_never_stamped_says_n_o_cop_y_in_a_word_and_what_to_do(): void
    {
        // P-572: before this card the line said this of a machine where a PROVEN set lay on the disk - it was looking at
        // /var/backups/mandrivnyk, the path of the nightly timer of P-444, which is not installed here.
        $text = DailyReport::skeleton(DailyReport::of($this->today(), $this->dir, null, null, $this->askTheHost([])));

        $this->assertStringContainsString('резерв             — НЕМАЄ: жодної копії диска', $text);
        $this->assertStringContainsString('tools/backup-disk.sh', $text, 'the line says what to do, not only that it is wrong');
        // P-588: and it may name the document again - it describes the manual disk now, which is why P-572 had
        // taken that pointer away.
        $this->assertStringContainsString('docs/backups.md', $text);
        $this->assertStringNotContainsString('tools/backup.sh run', $text, 'and not the dead command of P-444');
        $this->assertStringNotContainsString('НЕВІДОМО', $text);
    }

    public function test_a_copy_of_the_disk_is_named_by_its_date_and_the_proven_restore_by_its_own(): void
    {
        $data = DailyReport::of($this->today(), $this->dir, null, null, $this->askTheHost([
            $this->stamp('copy', '2026-10-27 03:00:00 UTC', '2026-10-27'),
            $this->stamp('copy', '2026-10-28 03:00:00 UTC', '2026-10-28'),
            $this->stamp('restore', '2026-10-28 03:05:00 UTC', '2026-10-28'),
        ]));
        $text = DailyReport::skeleton($data);

        $this->assertSame('have', $data['backup']['state']);
        $this->assertStringContainsString('остання копія '.ShopTime::format(new \DateTimeImmutable('2026-10-28 03:00:00 UTC')).' (ручний диск)', $text, 'the NEWEST copy, by its date');
        $this->assertStringContainsString('доведене відновлення: '.ShopTime::format(new \DateTimeImmutable('2026-10-28 03:05:00 UTC')), $text);
        $this->assertStringNotContainsString('на іншій машині', $text, 'P-572: the disk lies in the same flat; what matters is that it restores');
        $this->assertStringNotContainsString('увага:', $text, 'the newest set is the one that was proved: nothing to warn about');
        $this->assertDoesNotMatchRegularExpression('~нещодавно|свіж~u', $text, 'a date, never a word for it');
    }

    public function test_a_copy_whose_restore_was_never_proven_says_n_o_and_names_the_check(): void
    {
        $text = DailyReport::skeleton(DailyReport::of($this->today(), $this->dir, null, null, $this->askTheHost([
            $this->stamp('copy', '2026-10-28 03:00:00 UTC', '2026-10-28'),
        ])));

        $this->assertStringContainsString('доведене відновлення: НІ', $text);
        $this->assertStringContainsString('tools/backup-restore-check.sh', $text);
    }

    public function test_a_proof_of_an_older_set_does_not_pass_for_the_newest_copy(): void
    {
        // The set id is in the trace, so this is read and not guessed: a proof names the set it proved, and a copy made
        // after it is not proven by it. Without this the line would print a date of a proof that is about another file.
        $data = DailyReport::of($this->today(), $this->dir, null, null, $this->askTheHost([
            $this->stamp('copy', '2026-10-27 03:00:00 UTC', '2026-10-27'),
            $this->stamp('restore', '2026-10-27 03:05:00 UTC', '2026-10-27'),
            $this->stamp('copy', '2026-10-28 03:00:00 UTC', '2026-10-28'),
        ]));
        $text = DailyReport::skeleton($data);

        $this->assertFalse($data['backup']['ok']);
        $this->assertStringContainsString('доведене відновлення: '.ShopTime::format(new \DateTimeImmutable('2026-10-27 03:05:00 UTC')), $text, 'the date of the proof, which is true');
        $this->assertStringContainsString('увага: доведено відновлення набору db/2026-10-27, а остання копія — db/2026-10-28', $text);
    }

    public function test_nobody_having_asked_is_unknow_n_and_is_not_the_word_for_no_copy(): void
    {
        $text = DailyReport::skeleton(DailyReport::of($this->today(), $this->dir, null, null, $this->dir.'/never-written.tsv'));

        $this->assertStringContainsString('резерв             — НЕВІДОМО', $text);
        $this->assertStringNotContainsString('НЕМАЄ', $text, 'unknown must not pass for «no copy» - nor for «all is well»');
        $this->assertStringContainsString('tools/backup-state.sh', $text, 'what to run to ask');
        $this->assertStringContainsString('tools/backup-disk.sh', $text, 'and what to run if there is nothing to ask about');
    }

    public function test_an_answer_of_another_day_or_a_damaged_one_is_unknow_n_too(): void
    {
        $old = $this->dir.'/old.tsv';
        file_put_contents($old, "2020-01-01T10:00:00+00:00\tnone\tno\t1\tFAIL  no copy\n");
        $bad = $this->dir.'/bad.tsv';
        file_put_contents($bad, "garbage\n");

        foreach ([$old, $bad] as $file) {
            $data = DailyReport::of($this->today(), $this->dir, null, null, $file);
            $this->assertSame('unknown', $data['backup']['state'], basename($file));
        }
        $this->assertStringContainsString('останній запит був', DailyReport::skeleton(DailyReport::of($this->today(), $this->dir, null, null, $old)));
    }

    public function test_a_report_for_another_day_does_not_claim_the_state_of_today(): void
    {
        $state = $this->askTheHost([]);
        $text = DailyReport::skeleton(DailyReport::of('2019-03-01', $this->dir, null, null, $state));

        $this->assertStringContainsString('на цей день стан резерву не міряли', $text);
        $this->assertStringNotContainsString('НЕМАЄ', $text, 'today\'s absence is not that day\'s');
    }

    public function test_the_command_prints_the_backup_line(): void
    {
        $state = $this->askTheHost([]);
        Artisan::call('docs:day', ['--root' => $this->dir, '--backup' => $state, '--date' => $this->today()]);

        $this->assertStringContainsString('резерв             — НЕМАЄ', Artisan::output());
    }

    public function test_the_gate_does_not_know_the_word_backup_and_the_old_script_is_untouched(): void
    {
        $this->assertStringNotContainsStringIgnoringCase('backup', (string) file_get_contents(base_path('tools/verify.sh')), 'a schedule does not belong in the gate');
        $this->assertStringNotContainsString('backup-state', (string) file_get_contents(base_path('tools/backup.sh')), 'P-444 is left in place, neither asked nor rewritten (P-572)');
        $state = (string) file_get_contents(base_path('tools/backup-state.sh'));
        $this->assertStringNotContainsString('/var/backups', $state, 'P-572: the report no longer watches a path that does not exist on this machine');
        $this->assertStringNotContainsString('tools/backup.sh status', $state, 'and no longer asks the script of the timer');
        $this->assertStringContainsString('backup-disk-state.tsv', $state, 'it reads the trace the disk runs leave');
    }
}
