<?php

namespace Tests\Feature\Console;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P-397: tools/verify.sh compares the tree at the end of the run with the tree at the start. The real script is
 * copied into a throw-away git repository (outside the project tree) beside STUBS of the tools it calls and a fake
 * `docker`; the "tests" stub runs a hook that changes the tree mid-run, the way a second session does.
 */
class VerifyNoticesTheTreeMovingTest extends TestCase
{
    private string $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = sys_get_temp_dir().'/p397-'.bin2hex(random_bytes(4));
        mkdir($this->repo.'/tools', 0777, true);
        mkdir($this->repo.'/bin', 0777, true);
        mkdir($this->repo.'/storage/app', 0777, true);
        copy(base_path('tools/verify.sh'), $this->repo.'/tools/verify.sh');
        copy(base_path('storage/app/.gitignore'), $this->repo.'/storage/app/.gitignore');
        file_put_contents($this->repo.'/tools/task-dates.sh', "#!/usr/bin/env bash\necho dates\n");
        file_put_contents($this->repo.'/tools/test-parallel.sh', "#!/usr/bin/env bash\n[[ -n \"\$HOOK\" ]] && eval \"\$HOOK\"\nexit 0\n");
        file_put_contents($this->repo.'/bin/docker', "#!/usr/bin/env bash\nexit 0\n");
        file_put_contents($this->repo.'/tracked.txt', "one\n");
        file_put_contents($this->repo.'/dirty.txt', "one\n");
        foreach (['tools/verify.sh', 'tools/task-dates.sh', 'tools/test-parallel.sh', 'bin/docker'] as $f) {
            chmod($this->repo.'/'.$f, 0755);
        }
        $this->git('init', '-q');
        $this->git('add', '-A');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '-m', 'init');
        file_put_contents($this->repo.'/dirty.txt', "two\n"); // already dirty before the run
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->repo, $this->repo.'-slots']))->run();
        parent::tearDown();
    }

    private function git(string ...$args): void
    {
        (new Process(['git', ...$args], $this->repo))->mustRun();
    }

    /** @return array{int, string, string} */
    private function verify(string $hook = ''): array
    {
        $p = new Process(['bash', 'tools/verify.sh', 'x'], $this->repo, [
            'PATH' => $this->repo.'/bin:'.getenv('PATH'), 'HOOK' => $hook,
            // P-522: verify.sh writes a row to the run journal; never the real one from a test
            'TEST_RUN_LOG' => $this->repo.'/runs.log', 'GATE_SLOT_DIR' => $this->repo.'-slots',
        ]);
        $p->run();

        return [$p->getExitCode(), $p->getOutput(), $p->getErrorOutput()];
    }

    public function test_a_still_tree_is_ok_with_exit_zero_and_its_own_dates_file_is_not_movement(): void
    {
        [$code, $out, $err] = $this->verify();

        $this->assertSame(0, $code, $out.$err);
        $this->assertMatchesRegularExpression('/^  tree\s+ok\b/m', $out);
        $this->assertFileExists($this->repo.'/storage/app/task-dates.tsv', 'verify must have written its dates file');
        $this->assertStringContainsString('storage/app/task-dates.tsv', $out, 'the blind spot is named on every run');
        $this->assertStringContainsString('public/css/app/', $out);
    }

    public function test_the_exemption_of_the_dates_file_is_the_gitignore_and_nothing_else(): void
    {
        // The other side: were the file NOT ignored, the very first run would count its own trace as movement.
        file_put_contents($this->repo.'/storage/app/.gitignore', "# nothing ignored\n");
        [$code, , $err] = $this->verify();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('storage/app/task-dates.tsv', $err);
    }

    public function test_editing_a_file_mid_run_turns_the_tree_row_red_and_names_the_file(): void
    {
        [$code, $out, $err] = $this->verify('echo changed >> tracked.txt');

        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/^  tree\s+FAILED/m', $out);
        $this->assertStringContainsString('tracked.txt', $err);
        $this->assertStringContainsString('HEAD did not change', $err);
        $this->assertStringNotContainsString('dirty.txt', $err);
    }

    public function test_a_second_edit_of_an_already_dirty_file_is_seen_too(): void
    {
        [$code, , $err] = $this->verify('echo three > dirty.txt');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('dirty.txt', $err);
    }

    public function test_a_new_untracked_file_mid_run_is_seen(): void
    {
        [$code, , $err] = $this->verify('echo x > newcomer.txt');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('newcomer.txt', $err);
    }

    public function test_a_commit_mid_run_is_red_and_says_head_moved(): void
    {
        $hook = 'git add tracked.txt dirty.txt; echo more >> tracked.txt; git add tracked.txt; '
            .'git -c user.name=t -c user.email=t@t commit -q -m mid';
        [$code, $out, $err] = $this->verify($hook);

        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/^  tree\s+FAILED/m', $out);
        $this->assertStringContainsString('HEAD changed', $err);
    }

    public function test_the_other_rows_behave_as_before_a_failing_step_does_not_stop_the_rest(): void
    {
        file_put_contents($this->repo.'/bin/docker', "#!/usr/bin/env bash\nexit 3\n");
        [$code, $out] = $this->verify();

        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/^  board\s+FAILED \(exit 3\)/m', $out);
        $this->assertMatchesRegularExpression('/^  tests\s+ok\b/m', $out);
        $this->assertMatchesRegularExpression('/^  tree\s+ok\b/m', $out);
    }
}
