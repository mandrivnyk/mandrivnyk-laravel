<?php

namespace Tests\Feature\Console;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P-564: two gates on ONE prefix re-made tables under each other's feet (29.10: 761 and 1193 failures of 5038 on
 * mandrivnyk_app_test_verify, 23 s apart). The default prefix of tools/verify.sh is now the first FREE slot of a
 * small pool; a slot is taken by a flock of another gate (released by the kernel when the holder dies) or by a
 * live process with that DB_DATABASE. The real script runs in a throw-away repository beside stubs; the slot
 * directory and the journal are fakes, and both live OUTSIDE the throw-away repository: two gates share that
 * repository, and an untracked journal inside it would move the tree under the other gate (the "tree" row).
 * Nothing here asks the machine (rendezvous instead of sleeps, waiting for the holder to be ready), so the test
 * holds inside a real gate running beside other gates.
 */
class VerifyKeepsTwoGatesOffEachOthersDatabasesTest extends TestCase
{
    private const SLOT = 'mandrivnyk_app_test_verify';

    private string $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = sys_get_temp_dir().'/p564-'.bin2hex(random_bytes(4));
        mkdir($this->repo.'/tools', 0777, true);
        mkdir($this->repo.'/bin', 0777, true);
        mkdir($this->repo.'/storage/app', 0777, true);
        mkdir($this->repo.'-slots', 0777, true);
        copy(base_path('tools/verify.sh'), $this->repo.'/tools/verify.sh');
        copy(base_path('storage/app/.gitignore'), $this->repo.'/storage/app/.gitignore');
        file_put_contents($this->repo.'/tools/task-dates.sh', "#!/usr/bin/env bash\necho dates\n");
        // the tests step: records the prefix it was given OUTSIDE the tree, then waits until WAIT_FOR gates have arrived (a rendezvous, not a sleep: under a loaded machine a sleep lets the first gate finish before the second one starts)
        file_put_contents($this->repo.'/tools/test-parallel.sh', "#!/usr/bin/env bash\necho \"\$1\" >> \"\$SEEN\"\nfor i in \$(seq 1 1200); do [[ \$(wc -l < \"\$SEEN\") -ge \${WAIT_FOR:-0} ]] && break; sleep 0.1; done\nexit 0\n");
        // docker: `compose exec … sh -c` (the live-prefix scan) prints $LIVE; every other call is silent
        file_put_contents($this->repo.'/bin/docker', "#!/usr/bin/env bash\nif [[ \"\$*\" == *'sh -c'* ]]; then printf '%b' \"\${LIVE:-}\"; fi\nexit 0\n");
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
        (new Process(['rm', '-rf', $this->repo, $this->repo.'-slots', $this->repo.'-seen', $this->repo.'-seen.dates', $this->repo.'-runs.log']))->run();
        parent::tearDown();
    }

    private function process(array $args = [], array $env = []): Process
    {
        return new Process(['bash', 'tools/verify.sh', ...$args], $this->repo, $env + [
            'PATH' => $this->repo.'/bin:'.getenv('PATH'), 'TEST_RUN_LOG' => $this->repo.'-runs.log',
            'GATE_SLOT_DIR' => $this->repo.'-slots', 'SEEN' => $this->repo.'-seen',
        ]);
    }

    /** @return list<string> the prefixes the tests step was given, in order */
    private function seen(): array
    {
        return is_file($this->repo.'-seen') ? file($this->repo.'-seen', FILE_IGNORE_NEW_LINES) : [];
    }

    /** holds the flock of a slot the way another gate does, until the returned process is stopped */
    private function holder(string $slot): Process
    {
        $h = new Process(['bash', '-c', 'exec 9>"$1"; flock -n 9 && echo ready && exec sleep 60', 'x', $this->repo.'-slots/gate-slot-'.$slot.'.lock']);
        $h->start();
        $until = microtime(true) + 20;
        while (! str_contains($h->getOutput(), 'ready') && microtime(true) < $until) {
            usleep(50000);
        }
        $this->assertStringContainsString('ready', $h->getOutput(), 'the holder has the flock');

        return $h;
    }

    public function test_with_nobody_around_the_first_slot_is_used(): void
    {
        $p = $this->process();
        $p->run();

        $this->assertSame(0, $p->getExitCode());
        $this->assertSame([self::SLOT], $this->seen());
    }

    public function test_a_slot_held_by_another_gate_makes_this_one_take_the_next(): void
    {
        $h = $this->holder(self::SLOT);
        $p = $this->process();
        $p->run();
        $h->stop(0, SIGKILL);

        $this->assertSame(0, $p->getExitCode(), 'a busy slot blocks nothing');
        $this->assertSame([self::SLOT.'2'], $this->seen());
    }

    public function test_a_killed_holder_leaves_no_claim_behind(): void
    {
        $h = $this->holder(self::SLOT);
        $h->stop(0, SIGKILL);
        $p = $this->process();
        $p->run();

        $this->assertSame([self::SLOT], $this->seen(), 'the slot of a dead gate is free at once');
    }

    public function test_a_live_run_by_hand_on_the_slot_is_seen_without_any_flock(): void
    {
        $p = $this->process([], ['LIVE' => self::SLOT.'_test_7\nmandrivnyk_app_test_other\n']);
        $p->run();

        $this->assertSame([self::SLOT.'2'], $this->seen());
    }

    public function test_when_all_four_slots_are_taken_a_one_off_prefix_is_used(): void
    {
        $hs = [$this->holder(self::SLOT), $this->holder(self::SLOT.'2'), $this->holder(self::SLOT.'3'), $this->holder(self::SLOT.'4')];
        $p = $this->process();
        $p->run();
        foreach ($hs as $h) {
            $h->stop(0, SIGKILL);
        }

        $this->assertSame(0, $p->getExitCode());
        $this->assertMatchesRegularExpression('/^'.self::SLOT.'\d{2,}$/', $this->seen()[0] ?? '');
        $this->assertNotContains(self::SLOT.'2', $this->seen());
    }

    public function test_an_explicit_prefix_that_is_busy_is_refused_and_a_free_one_is_used_as_given(): void
    {
        $h = $this->holder('mandrivnyk_app_test_mine');
        $busy = $this->process(['mandrivnyk_app_test_mine']);
        $busy->run();
        $h->stop(0, SIGKILL);
        $free = $this->process(['mandrivnyk_app_test_mine']);
        $free->run();

        $this->assertSame(2, $busy->getExitCode());
        $this->assertStringContainsString('in use by another run', $busy->getErrorOutput());
        $this->assertSame(0, $free->getExitCode());
        $this->assertSame(['mandrivnyk_app_test_mine'], $this->seen());
    }

    public function test_two_gates_started_together_get_two_green_results_on_two_prefixes(): void
    {
        $a = $this->process([], ['WAIT_FOR' => '2']);
        $b = $this->process([], ['WAIT_FOR' => '2']);
        $a->start();
        $b->start();
        $a->wait();
        $b->wait();

        $this->assertSame(0, $a->getExitCode());
        $this->assertSame(0, $b->getExitCode());
        $seen = $this->seen();
        sort($seen);
        $this->assertSame([self::SLOT, self::SLOT.'2'], $seen, 'never the same databases');
    }

    public function test_the_closing_table_repeats_that_someone_else_was_working(): void
    {
        $ts = date('Y-m-d\TH:i:s', time() - 60);
        file_put_contents($this->repo.'-runs.log', implode("\t", [$ts, 'mandrivnyk_app_test_srv', 'mariadb-test', '24', '10', '10', '0', '60', '0', 'ok', ''])."\n");
        $p = $this->process();
        $p->run();
        $out = $p->getOutput();

        $this->assertSame(0, $p->getExitCode());
        $table = (int) strpos($out, '== verify: result');
        $this->assertGreaterThan($table, (int) strrpos($out, 'mandrivnyk_app_test_srv'), 'named again after the table');
        $this->assertStringContainsString('поряд був чужий прогін', substr($out, $table));
        $this->assertStringContainsString('бази цього прогону: '.self::SLOT, substr($out, $table));
    }

    public function test_without_company_the_closing_table_has_no_such_line(): void
    {
        $p = $this->process();
        $p->run();

        $this->assertStringNotContainsString('поряд був чужий прогін', $p->getOutput());
    }

    public function test_the_dates_file_is_replaced_whole_so_the_other_gate_never_reads_it_truncated(): void
    {
        file_put_contents($this->repo.'/storage/app/task-dates.tsv', "OLD\n");
        // what the other gate would read WHILE this one builds the new file
        file_put_contents($this->repo.'/tools/task-dates.sh', "#!/usr/bin/env bash\ncat storage/app/task-dates.tsv > \"\$SEEN.dates\"\necho NEW\n");
        $p = $this->process();
        $p->run();

        $this->assertSame("OLD\n", file_get_contents($this->repo.'-seen.dates'), 'the old file is whole until the new one is complete');
        $this->assertSame("NEW\n", file_get_contents($this->repo.'/storage/app/task-dates.tsv'));
        $this->assertSame([], glob($this->repo.'/storage/app/task-dates.tsv.*'), 'no temporary file is left');
    }
}
