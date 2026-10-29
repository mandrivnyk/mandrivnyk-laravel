<?php

namespace Tests\Feature\Console;

use App\Support\Docs\DailyReport;
use App\Support\Testing\FlakyRuns;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P-522: tools/verify.sh writes its OWN row into the run journal, so the verdict of the gate can be
 * re-read when the terminal is gone. The real script runs in a throw-away repository outside the project
 * tree, beside stubs of the tools it calls; TEST_RUN_LOG points at a file there, never at the real journal.
 *
 * A gate row has the same eleven tab-separated fields as a run row, but host (field 3) is "gate", fields 4-6
 * are "-", field 10 is gate-green | gate-red | gate-killed.
 */
class VerifyLeavesATraceInTheRunLogTest extends TestCase
{
    private string $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = sys_get_temp_dir().'/p522-'.bin2hex(random_bytes(4));
        mkdir($this->repo.'/tools', 0777, true);
        mkdir($this->repo.'/bin', 0777, true);
        mkdir($this->repo.'/storage/app', 0777, true);
        copy(base_path('tools/verify.sh'), $this->repo.'/tools/verify.sh');
        copy(base_path('storage/app/.gitignore'), $this->repo.'/storage/app/.gitignore');
        file_put_contents($this->repo.'/tools/task-dates.sh', "#!/usr/bin/env bash\nexit \${DATES_EXIT:-0}\n");
        file_put_contents($this->repo.'/tools/test-parallel.sh', "#!/usr/bin/env bash\n[[ -n \"\$SLOW\" ]] && sleep \"\$SLOW\"\nexit \${TESTS_EXIT:-0}\n");
        file_put_contents($this->repo.'/bin/docker', "#!/usr/bin/env bash\nexit \${DOCKER_EXIT:-0}\n");
        file_put_contents($this->repo.'/tracked.txt', "one\n");
        foreach (['tools/verify.sh', 'tools/task-dates.sh', 'tools/test-parallel.sh', 'bin/docker'] as $f) {
            chmod($this->repo.'/'.$f, 0755);
        }
        foreach ([['init', '-q'], ['add', '-A'], ['-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '-m', 'init']] as $args) {
            (new Process(['git', ...$args], $this->repo))->mustRun();
        }
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->repo, $this->repo.'-slots']))->run();
        parent::tearDown();
    }

    private function env(array $extra = []): array
    {
        return $extra + ['PATH' => $this->repo.'/bin:'.getenv('PATH'), 'TEST_RUN_LOG' => $this->repo.'/runs.log', 'GATE_SLOT_DIR' => $this->repo.'-slots'];
    }

    /** @return list<list<string>> the rows of the journal, split into fields */
    private function rows(): array
    {
        $file = $this->repo.'/runs.log';

        return is_file($file)
            ? array_map(fn (string $l) => explode("\t", $l), file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))
            : [];
    }

    public function test_a_green_gate_leaves_a_green_row(): void
    {
        $p = new Process(['bash', 'tools/verify.sh', 'mandrivnyk_app_test_x'], $this->repo, $this->env());
        $p->run();

        $this->assertSame(0, $p->getExitCode());
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertCount(11, $rows[0], 'the same eleven fields as a run row');
        $this->assertSame('mandrivnyk_app_test_x', $rows[0][1]);
        $this->assertSame(['gate', '-', '-', '-', '0'], array_slice($rows[0], 2, 5));
        $this->assertSame(['0', 'gate-green', ''], array_slice($rows[0], 8, 3));
    }

    public function test_a_red_gate_names_the_step_that_fell_first(): void
    {
        $p = new Process(['bash', 'tools/verify.sh', 'x'], $this->repo, $this->env(['DATES_EXIT' => '7']));
        $p->run();

        $this->assertSame(1, $p->getExitCode());
        $row = $this->rows()[0];
        $this->assertSame('gate-red', $row[9]);
        $this->assertSame('1', $row[8]);
        $this->assertStringStartsWith('first:dates:7 ', $row[10], 'dates fell first, with its own code');
        $this->assertStringContainsString('board=1', $row[10], 'board was not run because dates fell');
        $this->assertStringContainsString('tests=0', $row[10]);
    }

    public function test_a_later_red_step_is_named_when_the_earlier_ones_are_green(): void
    {
        $p = new Process(['bash', 'tools/verify.sh', 'x'], $this->repo, $this->env(['TESTS_EXIT' => '1']));
        $p->run();

        $row = $this->rows()[0];
        $this->assertSame('gate-red', $row[9]);
        $this->assertStringStartsWith('first:tests:1 ', $row[10]);
    }

    public function test_masking_the_exit_code_does_not_hide_the_verdict(): void
    {
        // the very mistake of 27.10: the caller reads the code of the `echo` that follows
        $p = Process::fromShellCommandline('bash tools/verify.sh x; echo "exit $?" >/dev/null', $this->repo, $this->env(['DATES_EXIT' => '1']));
        $p->run();

        $this->assertSame(0, $p->getExitCode(), 'the caller really did read a zero');
        $this->assertSame('gate-red', $this->rows()[0][9], 'and the journal still says red');
    }

    public function test_a_gate_killed_by_timeout_leaves_a_killed_row(): void
    {
        $p = Process::fromShellCommandline('timeout 1 bash tools/verify.sh x', $this->repo, $this->env(['SLOW' => '30']));
        $p->run();

        $this->assertSame(124, $p->getExitCode());
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('gate-killed', $rows[0][9]);
        $this->assertSame('143', $rows[0][8]);
        $this->assertStringContainsString('dates=0', $rows[0][10], 'what had already run is named');
    }

    public function test_the_readers_of_the_journal_work_on_both_kinds_of_rows(): void
    {
        $day = '2026-10-27';
        $run = fn (string $outcome, string $tests, string $secs, string $names) => implode("\t", [
            "{$day}T10:00:00", 'mandrivnyk_app_test_p900', 'mariadb-test', '4', $tests, '9', $outcome === 'ok' ? '0' : '1', $secs, $outcome === 'ok' ? '0' : '1', $outcome, $names,
        ]);
        $gate = fn (string $outcome) => implode("\t", [
            "{$day}T11:00:00", 'mandrivnyk_app_test_p900', 'gate', '-', '-', '-', $outcome === 'gate-green' ? '0' : '1', '999', $outcome === 'gate-green' ? '0' : '1', $outcome, $outcome === 'gate-green' ? '' : 'first:dates:1 dates=1',
        ]);
        $log = $this->repo.'/mixed.log';
        file_put_contents($log, implode("\n", [
            $run('ok', '4800', '60', ''),
            $run('failed', '4800', '70', 'Tests\\Unit\\MoneyTest::test_x'),
            $gate('gate-red'),
            $gate('gate-green'),
        ])."\n");

        $flaky = FlakyRuns::of($log);
        $this->assertSame(2, $flaky['rows'], 'gate rows are not runs');
        $this->assertSame(2, $flaky['full']);
        $this->assertSame(1, $flaky['red'], 'a red gate is not a red full run');
        $this->assertSame(1, $flaky['named']);
        $this->assertSame(['Tests\\Unit\\MoneyTest::test_x'], array_keys($flaky['tests']));

        $runs = DailyReport::runs($day, $this->repo, $log);
        $this->assertSame(2, $runs['count'], 'the gate row is not a run on the screen');
        $this->assertSame(1, $runs['failed']);
        $this->assertSame(65, $runs['median'], 'median of 60 and 70, not pulled by the gate 999 s');
    }

    public function test_task_dates_does_not_count_a_gate_row_as_a_run_of_the_card(): void
    {
        mkdir($this->repo.'/docs/tasks', 0777, true);
        copy(base_path('tools/task-dates.sh'), $this->repo.'/tools/task-dates-real.sh');
        file_put_contents($this->repo.'/docs/tasks/P-900-a-card.md', "# P-900: card\n\n```\nID:           P-900\nСтатус:       todo\n```\n");
        foreach ([['add', '-A'], ['-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '-m', 'cards']] as $args) {
            (new Process(['git', ...$args], $this->repo))->mustRun();
        }
        file_put_contents($this->repo.'/runs.log',
            "2026-10-27T10:00:00\tmandrivnyk_app_test_p900\tmariadb-test\t4\t4800\t9\t0\t60\t0\tok\t\n"
            ."2026-10-27T11:00:00\tmandrivnyk_app_test_p900\tgate\t-\t-\t-\t0\t999\t0\tgate-green\t\n");

        $p = new Process(['bash', 'tools/task-dates-real.sh'], $this->repo, $this->env());
        $p->run();

        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        $line = collect(explode("\n", $p->getOutput()))->first(fn ($l) => str_starts_with($l, 'P-900'));
        $this->assertNotNull($line);
        $this->assertStringEndsWith("\t60\t1", $line, 'one run of 60 s; the gate row (999 s) is not a run of the card');
    }
}
