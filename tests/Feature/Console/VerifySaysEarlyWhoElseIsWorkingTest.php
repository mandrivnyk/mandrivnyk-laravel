<?php

namespace Tests\Feature\Console;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P-553: tools/verify.sh says at the START when the run journal holds a fresh row of ANOTHER prefix, and at the
 * end, when the tree row is red, whether the moved paths can come from the commits of the run. It only READS the
 * journal and blocks nothing. The real script runs in a throw-away repository beside stubs; the journal is a fake
 * one handed in through TEST_RUN_LOG, never the real one.
 */
class VerifySaysEarlyWhoElseIsWorkingTest extends TestCase
{
    private string $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = sys_get_temp_dir().'/p553-'.bin2hex(random_bytes(4));
        mkdir($this->repo.'/tools', 0777, true);
        mkdir($this->repo.'/bin', 0777, true);
        mkdir($this->repo.'/storage/app', 0777, true);
        copy(base_path('tools/verify.sh'), $this->repo.'/tools/verify.sh');
        copy(base_path('storage/app/.gitignore'), $this->repo.'/storage/app/.gitignore');
        file_put_contents($this->repo.'/tools/task-dates.sh', "#!/usr/bin/env bash\necho dates\n");
        file_put_contents($this->repo.'/tools/test-parallel.sh', "#!/usr/bin/env bash\n[[ -n \"\$HOOK\" ]] && eval \"\$HOOK\"\nexit 0\n");
        file_put_contents($this->repo.'/bin/docker', "#!/usr/bin/env bash\nexit 0\n");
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

    private function row(string $prefix, int $secondsAgo, string $host = 'mariadb-test'): string
    {
        $ts = date('Y-m-d\TH:i:s', time() - $secondsAgo);

        return implode("\t", [$ts, $prefix, $host, '4', '100', '500', '0', '60', '0', 'ok', ''])."\n";
    }

    /** @return array{int, string, string} */
    private function verify(string $journal = '', ?string $hook = null, string $prefix = 'mandrivnyk_app_test_verify'): array
    {
        if ($journal !== '') {
            file_put_contents($this->repo.'/runs.log', $journal);
        }
        $p = new Process(['bash', 'tools/verify.sh', $prefix], $this->repo, [
            'PATH' => $this->repo.'/bin:'.getenv('PATH'), 'TEST_RUN_LOG' => $this->repo.'/runs.log', 'HOOK' => $hook ?? '', 'GATE_SLOT_DIR' => $this->repo.'-slots',
        ]);
        $p->run();

        return [$p->getExitCode(), $p->getOutput(), $p->getErrorOutput()];
    }

    public function test_a_fresh_row_of_another_prefix_is_named_before_the_first_step_and_the_run_goes_on(): void
    {
        [$code, $out] = $this->verify($this->row('mandrivnyk_app_test_q29', 60));

        $this->assertSame(0, $code, 'nothing is blocked: the gate is green');
        $this->assertStringContainsString('mandrivnyk_app_test_q29', $out);
        $this->assertLessThan(strpos($out, '== verify: dates'), strpos($out, 'mandrivnyk_app_test_q29'), 'said before the first step');
        $this->assertMatchesRegularExpression('/^  tests\s+ok\b/m', $out, 'the tests step ran');
    }

    public function test_our_own_prefix_is_never_called_someone_else_even_our_previous_gate_row(): void
    {
        $journal = $this->row('mandrivnyk_app_test_verify', 30).$this->row('mandrivnyk_app_test_verify', 20, 'gate');
        [$code, $out] = $this->verify($journal);

        $this->assertSame(0, $code);
        $this->assertStringNotContainsString('ANOTHER prefix', $out);
    }

    public function test_an_old_row_of_another_prefix_is_history_not_company(): void
    {
        [, $out] = $this->verify($this->row('mandrivnyk_app_test_q29', 900));

        $this->assertStringNotContainsString('ANOTHER prefix', $out);
    }

    public function test_a_missing_journal_breaks_nothing(): void
    {
        $this->assertFileDoesNotExist($this->repo.'/runs.log');
        [$code, $out] = $this->verify();

        $this->assertSame(0, $code);
        $this->assertStringNotContainsString('ANOTHER prefix', $out);
    }

    public function test_an_empty_journal_breaks_nothing(): void
    {
        file_put_contents($this->repo.'/runs.log', '');
        [$code, $out] = $this->verify();

        $this->assertSame(0, $code);
        $this->assertStringNotContainsString('ANOTHER prefix', $out);
    }

    public function test_the_notice_does_not_write_to_the_journal_or_move_the_tree(): void
    {
        $journal = $this->row('mandrivnyk_app_test_q29', 60);
        [, $out] = $this->verify($journal);

        $rows = file($this->repo.'/runs.log', FILE_IGNORE_NEW_LINES);
        $this->assertCount(2, $rows, 'our one gate row after the foreign one, nothing else');
        $this->assertSame(rtrim($journal), rtrim($rows[0], "\t"));
        $this->assertMatchesRegularExpression('/^  tree\s+ok\b/m', $out);
    }

    public function test_a_red_tree_with_head_still_says_the_paths_are_not_from_our_commits_and_names_the_row(): void
    {
        [$code, , $err] = $this->verify($this->row('mandrivnyk_app_test_q29', 60), 'echo changed >> tracked.txt');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('HEAD did not change', $err);
        $this->assertStringContainsString('none of these paths can come from our commits', $err);
        $this->assertStringContainsString('mandrivnyk_app_test_q29', $err);
    }

    public function test_a_red_tree_without_a_fresh_row_still_says_it_but_names_no_prefix(): void
    {
        [$code, , $err] = $this->verify('', 'echo changed >> tracked.txt');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('none of these paths can come from our commits', $err);
        $this->assertStringContainsString('no fresh row of another prefix', $err);
    }

    public function test_when_head_moved_each_path_is_marked_as_in_the_commits_or_not(): void
    {
        file_put_contents($this->repo.'/tracked.txt', "dirty before the run\n"); // a path that the mid-run commit takes off the list
        $hook = 'git add tracked.txt; git -c user.name=t -c user.email=t@t commit -q -m mid; echo x > stray.txt';
        [$code, , $err] = $this->verify('', $hook);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('HEAD changed', $err);
        $this->assertStringNotContainsString('none of these paths can come from our commits', $err);
        $this->assertMatchesRegularExpression('/stray\.txt\s+\(NOT in the commits of the run/', $err);
        $this->assertMatchesRegularExpression('/tracked\.txt\s+\(in the commits of the run\)/', $err);
    }
}
