<?php

namespace Tests\Feature\Deploy;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P-444: tools/backup.sh is what stands between a lost machine and a lost rental history. Its docker-bound
 * stages (dump, carry-off, restore) were proved by hand on 2026-10-24 (docs/backups.md, section 5); what is
 * pinned here is what needs no docker: that the restore can never aim at a real database, that a missing key
 * stops the run, and that `status` calls a stale or not-carried-off copy by its name.
 */
class BackupScriptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/p444-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** @param array<string, string> $env */
    private function run_(array $args, array $env = []): Process
    {
        $p = new Process([base_path('tools/backup.sh'), ...$args], base_path(), $env + ['BACKUP_DIR' => $this->dir,
            'BACKUP_KEY_FILE' => $this->dir.'/key']);
        $p->run();

        return $p;
    }

    #[Test]
    public function the_restore_refuses_a_name_that_could_be_a_real_database(): void
    {
        file_put_contents($this->dir.'/key', 'k');
        foreach (['mandrivnyk_app', 'mandrivnyk_app_test', 'mandrivnyk', 'mandrivnyk_app_test_1'] as $name) {
            $p = $this->run_(['restore-check'], ['BACKUP_RESTORE_DB' => $name]);
            $this->assertSame(1, $p->getExitCode(), $name);
            $this->assertStringContainsString('must start with mandrivnyk_app_test_restore', $p->getErrorOutput(), $name);
        }

        // The other direction: the scratch name passes the guard and reaches the next stage (there is no copy to restore here).
        $p = $this->run_(['restore-check'], ['BACKUP_RESTORE_DB' => 'mandrivnyk_app_test_restorecheck']);
        $this->assertStringContainsString('no copy to restore', $p->getErrorOutput());
    }

    #[Test]
    public function a_run_without_a_key_stops_before_touching_anything(): void
    {
        $p = $this->run_(['run']);
        $this->assertSame(1, $p->getExitCode());
        $this->assertStringContainsString('key file', $p->getErrorOutput());
        $this->assertSame([], glob($this->dir.'/db-*'));
    }

    #[Test]
    public function status_names_a_copy_that_never_left_the_machine_and_a_stale_one(): void
    {
        $copy = $this->dir.'/db-20261024T000000Z.sql.gz.enc';
        file_put_contents($copy, 'x');

        $p = $this->run_(['status']);
        $this->assertSame(1, $p->getExitCode());
        $this->assertStringContainsString('did not carry the copy off the machine', $p->getOutput());

        file_put_contents($this->dir.'/.offsite-ok', (string) time());
        $this->assertSame(0, $this->run_(['status'])->getExitCode());

        touch($copy, time() - 27 * 3600);
        $p = $this->run_(['status']);
        $this->assertSame(1, $p->getExitCode());
        $this->assertStringContainsString('27 h old', $p->getOutput());
    }

    #[Test]
    public function the_timer_runs_on_the_clock_of_the_shop_and_makes_up_a_missed_night(): void
    {
        $timer = (string) file_get_contents(base_path('tools/systemd/mandrivnyk-backup.timer'));
        $this->assertStringContainsString('Europe/Kyiv', $timer);
        $this->assertStringContainsString('Persistent=true', $timer);
        $this->assertStringContainsString('backup.sh run', (string) file_get_contents(base_path('tools/systemd/mandrivnyk-backup.service')));
    }

    /**
     * P-444: a backup that quietly stopped looks exactly like one that is working, so `tools/backup.sh status` is now
     * part of `deploy-check.sh` instead of waiting for someone to think of it. The stub stands in for the real copies:
     * what is tested here is that the check carries the lines through and lets the exit code decide.
     */
    public function test_the_deployment_check_carries_the_backup_status_through(): void
    {
        $dir = sys_get_temp_dir().'/p444dc-'.bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);

        $stub = function (string $out, int $code) use ($dir): string {
            $path = $dir.'/stub-'.$code.'.sh';
            file_put_contents($path, "#!/bin/sh\ncat <<'EOF'\n{$out}\nEOF\nexit {$code}\n");
            chmod($path, 0755);

            return $path;
        };

        try {
            $green = new Process(['bash', base_path('tools/deploy-check.sh'), 'backups'], base_path(), [
                'DEPLOY_CHECK_BACKUP' => $stub("ok    newest copy is 3 h old\nok    last carry-off 3 h ago", 0),
            ]);
            $green->run();
            $this->assertSame(0, $green->getExitCode(), $green->getOutput());
            $this->assertStringContainsString('ok    newest copy is 3 h old', $green->getOutput());

            $red = new Process(['bash', base_path('tools/deploy-check.sh'), 'backups'], base_path(), [
                'DEPLOY_CHECK_BACKUP' => $stub('FAIL  newest copy is 51 h old (more than 26)', 1),
            ]);
            $red->run();
            $this->assertSame(1, $red->getExitCode(), 'a stopped backup must fail the check');
            $this->assertStringContainsString('newest copy is 51 h old', $red->getOutput());
            $this->assertStringContainsString('FAIL  backups:', $red->getOutput(), 'the check says it was the backups');
        } finally {
            foreach (glob($dir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }
}
