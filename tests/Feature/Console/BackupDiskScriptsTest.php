<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P-555: tools/backup-disk.sh (a set onto the encrypted disk, with a manifest of every dump) and
 * tools/backup-restore-check.sh (the set is loaded into a test database and compared with the manifest).
 *
 * Where this lives: next to VerifySaysEarlyWhoElseIsWorkingTest (P-553), the other test that runs a real shell script in a
 * throw-away repository with stubs for what the test container does not have. The scripts are REAL, and so is the database:
 * the three "databases to save" are small databases that the test creates on the test server under the name
 * mandrivnyk_app_test_p555_*, and the stub `docker` runs the command of `docker compose exec` locally against it. Stubbed:
 * `docker` (there is no docker in the app container), `mountpoint` (a temporary folder is not a mount point), `zstd` (not
 * installed in the app container; the stub is `cat`, so the "zst" files here are plain SQL - the real zstd was proved on the
 * host, see the report of P-555) and the thin `mariadb`/`mariadb-dump` wrappers that add the host of the test server.
 *
 * The "disk" is a temporary folder: nothing here touches /mnt/backup.
 */
class BackupDiskScriptsTest extends TestCase
{
    private string $repo;

    private string $dest;

    private string $src;

    private string $bin;

    private string $token;

    /** @var list<string> */
    private array $databases = [];

    private const ENV_FILE = "APP_KEY=base64:SECRET_ENV_KEY_p555\nNOVA_POSHTA_API_KEY=SECRET_NP_TOKEN_p555\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = bin2hex(random_bytes(4));
        $root = sys_get_temp_dir().'/p555-'.$this->token;
        $this->repo = $root.'/repo';
        $this->dest = $root.'/disk';
        $this->src = $root.'/src';
        $this->bin = $root.'/bin';
        foreach ([$this->repo.'/tools', $this->dest, $this->src.'/legacy', $this->src.'/legacy-data', $this->bin] as $d) {
            mkdir($d, 0777, true);
        }
        foreach (['backup-disk.sh', 'backup-restore-check.sh'] as $f) {
            copy(base_path('tools/'.$f), $this->repo.'/tools/'.$f);
            chmod($this->repo.'/tools/'.$f, 0755);
        }
        file_put_contents($this->repo.'/.env', self::ENV_FILE);
        file_put_contents($this->repo.'/tracked.txt', "one\n");
        file_put_contents($this->src.'/legacy/a.txt', "legacy file\n");
        file_put_contents($this->src.'/legacy-data/b.txt', "legacy data file\n");
        foreach ([['init', '-q'], ['add', 'tracked.txt'], ['-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '-m', 'init']] as $args) {
            (new Process(['git', ...$args], $this->repo))->mustRun();
        }
        $this->stub('docker', <<<'SH'
            #!/usr/bin/env bash
            # `docker compose [flags] exec -T <service> <command…>`: the command runs HERE, against the test server.
            # A service named in DOWN_SERVICE answers like a stopped one.
            args=("$@"); i=0
            while [ "${args[$i]:-}" != "exec" ]; do i=$((i+1)); [ $i -lt ${#args[@]} ] || exit 2; done
            svc="${args[$((i+2))]}"
            [ "$svc" = "${DOWN_SERVICE:-}" ] && { echo "service $svc is not running" >&2; exit 1; }
            exec "${args[@]:$((i+3))}"
            SH);
        $this->stub('mountpoint', "#!/usr/bin/env bash\nexit 0\n");
        $this->stub('zstd', <<<'SH'
            #!/usr/bin/env bash
            file=""; test=0
            for a in "$@"; do [ -f "$a" ] && file="$a"; case "$a" in -t|-tq) test=1;; esac; done
            if [ $test = 1 ]; then cat "$file" >/dev/null; elif [ -n "$file" ]; then cat "$file"; else cat; fi
            SH);
        foreach (['mariadb', 'mariadb-dump'] as $tool) {
            $this->stub($tool, "#!/usr/bin/env bash\nexec /usr/bin/$tool --host=\"\$TESTDB_HOST\" --port=\"\$TESTDB_PORT\" --protocol=tcp \"\$@\"\n");
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->databases as $db) {
            DB::statement('DROP DATABASE IF EXISTS `'.$db.'`');
        }
        DB::statement('DROP DATABASE IF EXISTS `'.$this->restoreBase().'`');
        foreach (['_prokat', '_mandrivnyk'] as $suffix) {
            DB::statement('DROP DATABASE IF EXISTS `'.$this->restoreBase().$suffix.'`');
        }
        (new Process(['chmod', '-R', 'u+w', dirname($this->repo)]))->run();
        (new Process(['rm', '-rf', dirname($this->repo)]))->run();
        parent::tearDown();
    }

    private function stub(string $name, string $body): void
    {
        file_put_contents($this->bin.'/'.$name, preg_replace('/^ {12}/m', '', $body));
        chmod($this->bin.'/'.$name, 0755);
    }

    private function restoreBase(): string
    {
        return 'mandrivnyk_app_test_restore_p555'.$this->token;
    }

    /** @param array<string, int> $tables table => number of rows */
    private function makeDb(string $suffix, array $tables): string
    {
        $db = 'mandrivnyk_app_test_p555_'.$this->token.'_'.$suffix;
        $this->databases[] = $db;
        DB::statement('DROP DATABASE IF EXISTS `'.$db.'`');
        DB::statement('CREATE DATABASE `'.$db.'` CHARACTER SET utf8mb4');
        foreach ($tables as $table => $rows) {
            DB::statement("CREATE TABLE `$db`.`$table` (id int primary key, v varchar(40))");
            for ($i = 1; $i <= $rows; $i++) {
                DB::table("$db.$table")->insert(['id' => $i, 'v' => "рядок $i; INSERT INTO `x` VALUES (1)"]);
            }
        }

        return $db;
    }

    /** The three databases of the set: ours (4 tables, 5+2+0+1 rows), and two legacy ones. */
    private function makeSources(): void
    {
        $this->app_db = $this->makeDb('app', ['orders' => 5, 'clients' => 2, 'empty_one' => 0, 'migrations' => 1]);
        $this->prokat_db = $this->makeDb('prokat', ['shop_product' => 3, 'shop_order' => 4]);
        $this->shop_db = $this->makeDb('shop', ['wa_contact' => 6]);
    }

    private string $app_db = '';

    private string $prokat_db = '';

    private string $shop_db = '';

    /** @param array<string, string> $env */
    private function backup(array $env = [], string $script = 'backup-disk.sh', array $args = []): Process
    {
        $c = config('database.connections.'.config('database.default'));
        $p = new Process(['bash', 'tools/'.$script, ...$args], $this->repo, $env + [
            'PATH' => $this->bin.':'.getenv('PATH'),
            'BACKUP_DEST' => $this->dest,
            'BACKUP_SOURCE_ROOT' => $this->src,
            'BACKUP_APP_DB' => $this->app_db, 'BACKUP_LEGACY_PROKAT_DB' => $this->prokat_db, 'BACKUP_LEGACY_SHOP_DB' => $this->shop_db,
            'BACKUP_APP_USER' => $c['username'], 'BACKUP_APP_PASSVAR' => 'TESTDB_PW',
            'BACKUP_LEGACY_USER' => $c['username'], 'BACKUP_LEGACY_PASSVAR' => 'TESTDB_PW',
            'BACKUP_RESTORE_USER' => $c['username'], 'BACKUP_RESTORE_PASSVAR' => 'TESTDB_PW',
            'BACKUP_RESTORE_DB' => $this->restoreBase(),
            'TESTDB_PW' => (string) $c['password'], 'TESTDB_HOST' => (string) $c['host'], 'TESTDB_PORT' => (string) $c['port'],
        ]);
        $p->run();

        return $p;
    }

    private function everything(Process $p): string
    {
        return $p->getOutput().$p->getErrorOutput();
    }

    /** @return list<string> */
    private function sets(): array
    {
        return array_map('basename', glob($this->dest.'/mandrivnyk/db/[0-9]*') ?: []);
    }

    private function manifest(string $set, string $label): string
    {
        return (string) file_get_contents($this->dest.'/mandrivnyk/db/'.$set.'/'.$label.'.manifest.tsv');
    }

    public function test_without_a_mounted_disk_it_refuses_says_why_and_creates_nothing(): void
    {
        $this->makeSources();
        unlink($this->bin.'/mountpoint'); // the REAL mountpoint: a temporary folder is not a mount point
        $missing = dirname($this->dest).'/not-mounted-'.$this->token;

        foreach ([$this->dest, $missing] as $where) {
            $p = $this->backup(['BACKUP_DEST' => $where]);
            $this->assertSame(3, $p->getExitCode(), $this->everything($p));
            $this->assertStringContainsString('is not a mounted disk', $p->getErrorOutput());
            $this->assertStringContainsString('Nothing was written', $p->getErrorOutput());
        }
        $this->assertSame([], array_values(array_diff(scandir($this->dest), ['.', '..'])), 'not one entry appeared on the "disk"');
        $this->assertDirectoryDoesNotExist($missing, 'no directory was made where the disk should have been');
    }

    public function test_a_set_holds_a_manifest_for_every_dump_with_the_tables_and_their_rows(): void
    {
        $this->makeSources();
        $p = $this->backup();

        $this->assertSame(0, $p->getExitCode(), $this->everything($p));
        $this->assertCount(1, $this->sets());
        $set = $this->sets()[0];
        $this->assertSame("clients\t2\nempty_one\t0\nmigrations\t1\norders\t5\n", $this->manifest($set, 'mandrivnyk_app'));
        $this->assertSame("shop_order\t4\nshop_product\t3\n", $this->manifest($set, 'legacy-prokat'));
        $this->assertSame("wa_contact\t6\n", $this->manifest($set, 'legacy-mandrivnyk'));
        foreach (['mandrivnyk_app', 'legacy-prokat', 'legacy-mandrivnyk'] as $label) {
            $this->assertFileExists($this->dest.'/mandrivnyk/db/'.$set.'/'.$label.'.sql.zst');
        }
        $this->assertStringContainsString('mandrivnyk_app: 4 tables, 8 rows', $p->getOutput());
        // a row whose TEXT looks like an INSERT must not count as one (it is escaped on one line, and counted once)
        $this->assertStringContainsString("shop_order\t4", $this->manifest($set, 'legacy-prokat'));
    }

    public function test_an_empty_dump_fails_the_whole_set_and_names_the_database(): void
    {
        $this->makeSources();
        $this->prokat_db = $this->makeDb('prokat_empty', []); // exists, weighs next to nothing, has no tables - the 29.10 incident
        $p = $this->backup();

        $this->assertSame(1, $p->getExitCode(), $this->everything($p));
        $this->assertStringContainsString("database '".$this->prokat_db."'", $p->getErrorOutput());
        $this->assertStringContainsString('ZERO tables', $p->getErrorOutput());
        $this->assertSame([], $this->sets(), 'the good dumps of the same run are not left as a set either');
        $this->assertSame([], glob($this->dest.'/mandrivnyk/db/.partial-*') ?: []);
        $this->assertFileDoesNotExist($this->dest.'/README.md', 'no README claiming a fresh copy');
    }

    public function test_a_dump_with_fewer_tables_than_the_previous_set_fails_and_leaves_the_previous_set_alone(): void
    {
        $this->makeSources();
        $this->assertSame(0, $this->backup()->getExitCode());
        $first = $this->sets();
        DB::statement('DROP TABLE `'.$this->app_db.'`.`empty_one`');

        $p = $this->backup();

        $this->assertSame(1, $p->getExitCode(), $this->everything($p));
        $this->assertStringContainsString("database '".$this->app_db."'", $p->getErrorOutput());
        $this->assertStringContainsString('holds 3 tables, the previous set ('.$first[0].') had 4', $p->getErrorOutput());
        $this->assertSame($first, $this->sets());
        $this->assertSame("clients\t2\nempty_one\t0\nmigrations\t1\norders\t5\n", $this->manifest($first[0], 'mandrivnyk_app'));
    }

    public function test_the_big_files_are_written_once_and_again_only_when_their_content_changed(): void
    {
        // The one big-files tree the script archives is `uploads` (app/storage/app, user uploads and images); the legacy
        // file tree is no longer archived to the disk (only the legacy DATABASES are dumped), so the source lives here.
        $this->makeSources();
        $uploads = $this->src.'/app/storage/app';
        mkdir($uploads, 0777, true);
        file_put_contents($uploads.'/upload.txt', "an upload\n");
        $archive = fn (string $dir) => $this->dest.'/mandrivnyk/files/'.$dir.'/uploads.tar.zst';

        $one = $this->backup();
        $this->assertSame(0, $one->getExitCode(), $this->everything($one));
        $dirs = array_map('basename', glob($this->dest.'/mandrivnyk/files/*'));
        $this->assertCount(1, $dirs);
        $this->assertFileExists($archive($dirs[0]));
        $this->assertFileExists($this->dest.'/mandrivnyk/repo/mandrivnyk-app-'.$dirs[0].'.bundle');
        $before = stat($archive($dirs[0]));
        $bundleCount = count(glob($this->dest.'/mandrivnyk/repo/*.bundle'));
        sleep(1);

        $two = $this->backup();
        $this->assertSame(0, $two->getExitCode(), $this->everything($two));
        $this->assertStringContainsString('same  uploads unchanged', $two->getOutput());
        $this->assertStringContainsString('same  git bundle unchanged', $two->getOutput());
        $this->assertStringContainsString('same  .env unchanged', $two->getOutput());
        $this->assertSame($before['mtime'], stat($archive($dirs[0]))['mtime'], 'the archive was not rewritten');
        $this->assertSame($dirs, array_map('basename', glob($this->dest.'/mandrivnyk/files/*')), 'no new folder of files');
        $this->assertCount($bundleCount, glob($this->dest.'/mandrivnyk/repo/*.bundle'));
        $this->assertCount(2, $this->sets(), 'the databases, in contrast, are saved on every run');

        file_put_contents($uploads.'/upload.txt', "an upload, now longer\n");
        $three = $this->backup();
        $this->assertSame(0, $three->getExitCode(), $this->everything($three));
        $this->assertStringContainsString('ok    uploads ->', $three->getOutput());
        $this->assertCount(2, glob($this->dest.'/mandrivnyk/files/*/uploads.tar.zst'), 'the old version stays, the new one is beside it');

        // Two versions now lie in files/<date> and files/<date>-HHMMSS. The NEWEST must be found by the byte order of the names:
        // in a locale that ignores the hyphen the plain date sorts last, and the first real run of 29.10 rewrote 3.6 GB
        // for nothing because of it. The container has only the C locale, so the script's own `export LC_ALL=C` is pinned
        // as text too: this test cannot make the host locale appear.
        $four = $this->backup();
        $this->assertSame(0, $four->getExitCode(), $this->everything($four));
        $this->assertStringContainsString('same  uploads unchanged since '.date('Y-m-d').'-', $four->getOutput());
        $this->assertCount(2, glob($this->dest.'/mandrivnyk/files/*/uploads.tar.zst'));
        foreach (['backup-disk.sh', 'backup-restore-check.sh'] as $f) {
            $this->assertMatchesRegularExpression('/^export LC_ALL=C$/m', (string) file_get_contents(base_path('tools/'.$f)), $f);
        }
    }

    public function test_an_old_set_is_pruned_but_the_only_copy_of_a_kind_never_is(): void
    {
        $this->makeSources();
        $uploads = $this->src.'/app/storage/app';
        mkdir($uploads, 0777, true);
        file_put_contents($uploads.'/upload.txt', "an upload\n");
        $this->assertSame(0, $this->backup()->getExitCode());
        // make everything that the first run wrote look four years old
        $old = '2020-01-01';
        $m = $this->dest.'/mandrivnyk';
        $set = $this->sets()[0];
        $filesDir = basename(glob($m.'/files/*')[0]);
        rename($m.'/db/'.$set, $m.'/db/'.$old);
        rename($m.'/files/'.$filesDir, $m.'/files/'.$old);
        rename($m.'/repo/mandrivnyk-app-'.$filesDir.'.bundle', $m.'/repo/mandrivnyk-app-'.$old.'.bundle');
        rename($m.'/repo/mandrivnyk-app-'.$filesDir.'.bundle.sig', $m.'/repo/mandrivnyk-app-'.$old.'.bundle.sig');
        rename($m.'/env/.env-'.$filesDir, $m.'/env/.env-'.$old);

        $p = $this->backup(['BACKUP_KEEP_DAYS' => '30']);

        $this->assertSame(0, $p->getExitCode(), $this->everything($p));
        $this->assertSame([date('Y-m-d')], $this->sets(), 'the four-year-old set went, because a newer one exists');
        // the big files did not change: the 2020 archive is the ONLY one of its kind, and it stays
        $this->assertFileExists($m.'/files/'.$old.'/uploads.tar.zst');
        $this->assertFileExists($m.'/repo/mandrivnyk-app-'.$old.'.bundle');
        $this->assertFileExists($m.'/env/.env-'.$old);
        $this->assertStringContainsString('prune', $p->getOutput());
    }

    public function test_the_only_set_is_never_pruned_even_when_keep_days_is_zero(): void
    {
        $this->makeSources();
        mkdir($this->dest.'/mandrivnyk/db/2020-01-01', 0777, true);
        file_put_contents($this->dest.'/mandrivnyk/db/2020-01-01/mandrivnyk_app.sql.zst', '');

        // the new run fails (an empty database), so nothing may be pruned: the old set is the only one
        $this->prokat_db = $this->makeDb('prokat_empty', []);
        $p = $this->backup(['BACKUP_KEEP_DAYS' => '0']);

        $this->assertSame(1, $p->getExitCode());
        $this->assertSame(['2020-01-01'], $this->sets());
    }

    public function test_the_readme_on_the_disk_gets_a_fresh_date_and_the_list_and_keeps_the_owners_text(): void
    {
        $this->makeSources();
        $uploads = $this->src.'/app/storage/app';
        mkdir($uploads, 0777, true);
        file_put_contents($uploads.'/upload.txt', "an upload\n");
        file_put_contents($this->dest.'/README.md', "# Owner text\nkeep me\n");
        $this->assertSame(0, $this->backup()->getExitCode());
        $this->assertSame(0, $this->backup()->getExitCode());

        $readme = (string) file_get_contents($this->dest.'/README.md');
        $this->assertStringContainsString("# Owner text\nkeep me", $readme);
        $this->assertSame(1, substr_count($readme, '<!-- backup-disk:begin -->'), 'the block is replaced, not appended twice');
        $this->assertStringContainsString('Остання копія: '.date('Y-m-d'), $readme);
        $this->assertStringContainsString('mandrivnyk_app.sql.zst`: 4 таблиць, 8 рядків', $readme);
        // the second run found the uploads tree unchanged, so the README names it as kept, not rewritten
        $this->assertStringContainsString('uploads: unchanged', $readme);
        $this->assertStringContainsString('перевипускаються', $readme);
    }

    public function test_a_service_that_is_not_running_is_named_and_not_started_and_nothing_is_written(): void
    {
        $this->makeSources();
        $p = $this->backup(['DOWN_SERVICE' => 'legacy-db']);

        $this->assertSame(3, $p->getExitCode(), $this->everything($p));
        $this->assertStringContainsString("the service 'legacy-db' is not running", $p->getErrorOutput());
        $this->assertStringContainsString('docker compose --profile legacy up -d legacy-db', $p->getErrorOutput());
        $this->assertSame([], array_values(array_diff(scandir($this->dest), ['.', '..'])));
    }

    public function test_neither_the_database_password_nor_a_word_of_the_env_file_reaches_the_output_and_the_copy_is_mode_600(): void
    {
        $this->makeSources();
        $password = (string) config('database.connections.'.config('database.default').'.password');
        $this->assertNotSame('', $password, 'an empty password would make this test prove nothing');

        $ok = $this->backup();
        $this->assertSame(0, $ok->getExitCode(), $this->everything($ok));
        $this->prokat_db = 'mandrivnyk_app_test_p555_does_not_exist'; // and the path of a failure, where mariadb prints errors
        $bad = $this->backup();
        $this->assertSame(1, $bad->getExitCode());

        foreach ([$ok, $bad] as $run) {
            $out = $this->everything($run);
            $this->assertStringNotContainsString($password, $out);
            $this->assertStringNotContainsString('SECRET_ENV_KEY_p555', $out);
            $this->assertStringNotContainsString('SECRET_NP_TOKEN_p555', $out);
            $this->assertStringNotContainsString('NOVA_POSHTA_API_KEY', $out);
        }
        $copy = glob($this->dest.'/mandrivnyk/env/.env-*');
        $this->assertCount(1, $copy);
        $this->assertSame(0600, fileperms($copy[0]) & 0777);
        $this->assertSame(self::ENV_FILE, file_get_contents($copy[0]));
        $this->assertStringNotContainsString('SECRET', (string) file_get_contents($this->dest.'/README.md'));
    }

    public function test_the_script_touches_no_tracked_file_and_leaves_only_the_host_trace(): void
    {
        $this->makeSources();
        $this->assertSame(0, $this->backup()->getExitCode());

        $status = new Process(['git', 'status', '--porcelain', '--untracked-files=all'], $this->repo);
        $status->mustRun();
        $lines = array_values(array_filter(explode("\n", trim($status->getOutput()))));
        sort($lines);
        // Nothing tracked moved, and the only untracked files are the ones this test and the script itself put there: the
        // two scripts copied in by setUp, the .env the script copied FROM, and the host trace of P-572 - which in the real
        // repository lies under storage/app, where `*` is git-ignored.
        $this->assertSame([
            '?? .env',
            '?? storage/app/backup-disk-state.tsv',
            '?? tools/backup-disk.sh',
            '?? tools/backup-restore-check.sh',
        ], $lines);
        $this->assertStringNotContainsString('M ', $status->getOutput());
    }

    /**
     * P-572: the daily report cannot look at the disk, because the disk is unmounted most of the time. So a successful run
     * leaves a line on the HOST - and a run that failed leaves the previous line alone, because «the last successful copy
     * was made then» stays true.
     */
    public function test_a_successful_set_tells_the_host_and_a_failed_run_leaves_that_line_alone(): void
    {
        $trace = $this->repo.'/storage/app/backup-disk-state.tsv';
        $this->makeSources();

        $one = $this->backup();
        $this->assertSame(0, $one->getExitCode(), $this->everything($one));
        $this->assertFileExists($trace);
        $this->assertMatchesRegularExpression('~^\S+\tcopy\tdb/'.date('Y-m-d').'\n$~', (string) file_get_contents($trace));
        $this->assertStringContainsString('the host was told about this set: copy db/'.$this->sets()[0], $one->getOutput());
        $onDisk = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dest, \FilesystemIterator::SKIP_DOTS)) as $entry) {
            if (str_contains($entry->getFilename(), 'backup-disk-state')) {
                $onDisk[] = (string) $entry;
            }
        }
        $this->assertSame([], $onDisk, 'the trace is on the host, never on the disk: the disk goes away, the trace must not');

        sleep(1);
        $two = $this->backup();
        $this->assertSame(0, $two->getExitCode(), $this->everything($two));
        $this->assertCount(2, explode("\n", trim((string) file_get_contents($trace))), 'it is appended to, not rewritten');
        $after = (string) file_get_contents($trace);

        $this->prokat_db = $this->makeDb('prokat_empty', []);   // the 29.10 incident: a dump with no tables
        $bad = $this->backup();
        $this->assertSame(1, $bad->getExitCode());
        $this->assertSame($after, (string) file_get_contents($trace), 'a failed run says nothing about a copy it did not make');
    }

    public function test_the_restore_check_stamps_the_proof_beside_the_copy(): void
    {
        $trace = $this->repo.'/storage/app/backup-disk-state.tsv';
        $this->makeSources();
        $this->assertSame(0, $this->backup()->getExitCode());
        $set = $this->sets()[0];

        $p = $this->backup([], 'backup-restore-check.sh');

        $this->assertSame(0, $p->getExitCode(), $this->everything($p));
        $this->assertStringContainsString('the host was told about the proof: restore db/'.$set, $p->getOutput());
        $lines = explode("\n", trim((string) file_get_contents($trace)));
        $this->assertCount(2, $lines);
        $this->assertMatchesRegularExpression('~^\S+\trestore\tdb/'.preg_quote($set, '~').'$~', $lines[1]);

        // A check that failed proves nothing, so it stamps nothing.
        file_put_contents($this->dest.'/mandrivnyk/db/'.$set.'/mandrivnyk_app.manifest.tsv', "clients\t2\nmigrations\t1\norders\t5\n");
        $q = $this->backup([], 'backup-restore-check.sh');
        $this->assertSame(1, $q->getExitCode());
        $this->assertSame($lines, explode("\n", trim((string) file_get_contents($trace))));
    }

    public function test_the_restore_check_brings_the_newest_set_up_and_the_manifest_matches(): void
    {
        $this->makeSources();
        $this->assertSame(0, $this->backup()->getExitCode());

        $p = $this->backup([], 'backup-restore-check.sh');

        $this->assertSame(0, $p->getExitCode(), $this->everything($p));
        $this->assertStringContainsString('ok    mandrivnyk_app: 4 tables, 8 rows', $p->getOutput());
        $this->assertStringContainsString('ok    legacy-prokat: 2 tables, 7 rows', $p->getOutput());
        $this->assertStringContainsString('ok    legacy-mandrivnyk: 1 tables, 6 rows', $p->getOutput());
        $this->assertStringContainsString('3 database(s) equal their manifests', $p->getOutput());
        $left = DB::select("SHOW DATABASES LIKE '".$this->restoreBase()."%'");
        $this->assertSame([], $left, 'the test databases of the restore are dropped afterwards');
    }

    public function test_a_row_missing_from_the_dump_or_a_wrong_manifest_fails_the_restore_check_with_the_table(): void
    {
        $this->makeSources();
        $this->assertSame(0, $this->backup()->getExitCode());
        $set = $this->dest.'/mandrivnyk/db/'.$this->sets()[0];

        // (a) a row is gone from the dump itself (the "zst" of this test is plain SQL)
        $dump = (string) file_get_contents($set.'/legacy-prokat.sql.zst');
        $cut = preg_replace('/^INSERT INTO `shop_order` VALUES \(4,.*\n/m', '', $dump, 1, $n);
        $this->assertSame(1, $n);
        file_put_contents($set.'/legacy-prokat.sql.zst', $cut);
        $p = $this->backup([], 'backup-restore-check.sh');
        $this->assertSame(1, $p->getExitCode(), $this->everything($p));
        $this->assertStringContainsString('table shop_order: the manifest says 4 rows, the restore has 3', $p->getErrorOutput());
        $this->assertStringContainsString('ok    mandrivnyk_app', $p->getOutput(), 'the other databases are still reported');
        file_put_contents($set.'/legacy-prokat.sql.zst', $dump);

        // (b) a table the manifest does not know
        file_put_contents($set.'/mandrivnyk_app.manifest.tsv', "clients\t2\nmigrations\t1\norders\t5\n");
        $q = $this->backup([], 'backup-restore-check.sh');
        $this->assertSame(1, $q->getExitCode());
        $this->assertStringContainsString('table empty_one: restored, but not in the manifest', $q->getErrorOutput());
    }

    public function test_the_restore_check_refuses_an_unmounted_disk_a_non_test_name_and_a_set_without_manifest(): void
    {
        $this->makeSources();
        $this->assertSame(0, $this->backup()->getExitCode());

        foreach (['mandrivnyk_app', 'mandrivnyk_app_test', 'mandrivnyk', 'mandrivnyk_app_test_1'] as $name) {
            $p = $this->backup(['BACKUP_RESTORE_DB' => $name], 'backup-restore-check.sh');
            $this->assertSame(3, $p->getExitCode(), $name);
            $this->assertStringContainsString('must start with mandrivnyk_app_test_restore', $p->getErrorOutput());
        }

        $set = $this->dest.'/mandrivnyk/db/'.$this->sets()[0];
        foreach (glob($set.'/*.manifest.tsv') as $m) {
            unlink($m);
        }
        $p = $this->backup([], 'backup-restore-check.sh');
        $this->assertSame(1, $p->getExitCode());
        $this->assertStringContainsString('has no manifest', $p->getErrorOutput());

        unlink($this->bin.'/mountpoint');
        $p = $this->backup([], 'backup-restore-check.sh');
        $this->assertSame(3, $p->getExitCode());
        $this->assertStringContainsString('is not a mounted disk', $p->getErrorOutput());
    }

    public function test_both_scripts_are_valid_bash(): void
    {
        foreach (['backup-disk.sh', 'backup-restore-check.sh'] as $f) {
            $p = new Process(['bash', '-n', base_path('tools/'.$f)]);
            $p->run();
            $this->assertSame(0, $p->getExitCode(), $f.': '.$p->getErrorOutput());
        }
    }
}
