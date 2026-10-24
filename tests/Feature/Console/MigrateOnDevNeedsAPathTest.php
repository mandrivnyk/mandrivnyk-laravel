<?php

namespace Tests\Feature\Console;

use App\Console\Commands\DevGuardedMigrateCommand as Guarded;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * docs/tasks/M-15-migrate-path-only.md: `migrate` with no arguments applies
 * every pending migration in the directory, whoever wrote it, which twice in
 * one day carried another agent's unfinished work onto dev. On dev it now
 * refuses without `--path`; on a test database nothing changed, because there
 * the tree is dirty by definition.
 *
 * The refusal is checked against a dev-shaped database name that does not
 * exist. If the guard ever stopped working the command would fail to connect
 * rather than migrate the real dev database — a test about protecting dev must
 * not be able to damage it.
 */
class MigrateOnDevNeedsAPathTest extends TestCase
{
    public function test_a_test_database_is_not_guarded_and_the_dev_one_is(): void
    {
        $this->assertFalse(Guarded::isGuarded('mandrivnyk_app_test'), 'the shared test database');
        $this->assertFalse(Guarded::isGuarded('mandrivnyk_app_test_p99'), 'a runner prefix (M-11)');
        $this->assertFalse(Guarded::isGuarded('mandrivnyk_app_test_test_3'), 'a parallel process database (P-73)');

        $this->assertTrue(Guarded::isGuarded('mandrivnyk_app'), 'dev, the reference database');
        $this->assertTrue(Guarded::isGuarded('mandrivnyk_app_production'), 'anything else is treated as dev, not as a test');
    }

    public function test_the_current_run_is_on_a_test_database_so_migrate_still_works(): void
    {
        $database = (string) DB::connection()->getDatabaseName();

        $this->assertFalse(Guarded::isGuarded($database), "tests must run on a test database, not on {$database}");
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
    }

    public function test_on_dev_the_command_refuses_without_a_path_and_says_how(): void
    {
        $this->pointAtDevShapedDatabase();

        $code = Artisan::call('migrate', ['--force' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('лише з --path', $output);
        $this->assertStringContainsString('--path=database/migrations/', $output, 'the refusal must say how to do it right');
        $this->assertStringContainsString('mandrivnyk_app_test', $output, 'and that a test database is unaffected');
    }

    public function test_the_refusal_names_the_pending_migrations_git_does_not_know(): void
    {
        $repository = sys_get_temp_dir().'/p229-repo-'.getmypid().'-'.bin2hex(random_bytes(4));
        $name = 'zzzz_m15_probe.php';
        mkdir($repository.'/database/migrations', 0775, true);

        try {
            exec('git init -q '.escapeshellarg($repository).' 2>&1', $ignored, $status);
            $this->assertSame(0, $status, 'git must be able to make a throwaway repository');
            file_put_contents($repository.'/database/migrations/'.$name, "<?php\n// M-15 probe, lives in a temp repository.\n");

            config(['migrate_guard.repository' => $repository]);
            $this->pointAtDevShapedDatabase();
            Artisan::call('migrate', ['--force' => true]);
            $output = Artisan::output();

            $this->assertStringContainsString('яких ще немає в git', $output);
            $this->assertStringContainsString('database/migrations/'.$name, $output, 'the file the guard saved us from must be named');
        } finally {
            exec('rm -rf '.escapeshellarg($repository));
        }
    }

    public function test_the_refusal_text_is_the_same_whatever_git_says(): void
    {
        config(['migrate_guard.repository' => sys_get_temp_dir().'/p229-no-such-repo-'.getmypid()]);
        $this->pointAtDevShapedDatabase();

        $code = Artisan::call('migrate', ['--force' => true]);
        $output = preg_replace('/\s+/u', ' ', Artisan::output());

        $this->assertSame(1, $code);
        foreach ([
            'Відмова: на dev-базі (mandrivnyk_app_m15_no_such_db) `migrate` виконується лише з --path.',
            'Без нього приїдуть УСІ незастосовані міграції, зокрема чужі незакомічені.',
            'Накотіть названу: php artisan migrate --path=database/migrations/<файл>.php',
            'Тестова база цього не стосується: DB_DATABASE=mandrivnyk_app_test… працює як працювала.',
        ] as $line) {
            $this->assertStringContainsString($line, $output);
        }
        $this->assertStringNotContainsString('яких ще немає в git', $output);
    }

    public function test_a_path_run_applies_only_the_file_it_names(): void
    {
        $dir = storage_path('app/testing/m15-'.getmypid());
        @mkdir($dir, 0775, true);

        $this->writeMigration($dir, '2099_01_01_000001_create_m15_wanted_table.php', 'm15_wanted');
        $this->writeMigration($dir, '2099_01_01_000002_create_m15_unwanted_table.php', 'm15_unwanted');

        try {
            Artisan::call('migrate', [
                '--force' => true,
                '--path' => $dir.'/2099_01_01_000001_create_m15_wanted_table.php',
                '--realpath' => true,
            ]);

            $this->assertTrue(Schema::hasTable('m15_wanted'), 'the named migration ran');
            $this->assertFalse(Schema::hasTable('m15_unwanted'), 'the one beside it did not, which is the whole point');
        } finally {
            Schema::dropIfExists('m15_wanted');
            Schema::dropIfExists('m15_unwanted');
            DB::table('migrations')->where('migration', 'like', '%m15_%')->delete();
            @unlink($dir.'/2099_01_01_000001_create_m15_wanted_table.php');
            @unlink($dir.'/2099_01_01_000002_create_m15_unwanted_table.php');
            @rmdir($dir);
        }
    }

    public function test_on_dev_a_path_to_the_whole_directory_is_refused_in_every_spelling(): void
    {
        $this->pointAtDevShapedDatabase();
        config(['migrate_guard.repository' => sys_get_temp_dir().'/p441-no-such-repo-'.getmypid()]);

        foreach ([
            ['--path' => 'database/migrations'],
            ['--path' => 'database/migrations/'],
            ['--path' => './database/migrations'],
            ['--path' => 'database/../database/migrations'],
            ['--path' => base_path('database/migrations'), '--realpath' => true],
            ['--path' => base_path('database/migrations')],
            ['--path' => ['database/migrations/'.basename((string) glob(base_path('database/migrations/*.php'))[0]), 'database/migrations']],
        ] as $options) {
            $code = Artisan::call('migrate', ['--force' => true] + $options);
            $this->assertSame(1, $code, json_encode($options));
            $this->assertStringContainsString('Відмова', Artisan::output(), json_encode($options));
        }
    }

    public function test_on_dev_a_named_file_or_several_pass_the_guard(): void
    {
        $this->pointAtDevShapedDatabase();
        $file = 'database/migrations/'.basename((string) glob(base_path('database/migrations/*.php'))[0]);

        // Past the guard the command tries to connect to a database that does not exist and
        // fails there, not with the refusal: the refusal is what this asserts is absent.
        foreach ([['--path' => $file], ['--path' => [$file, $file]]] as $options) {
            try {
                Artisan::call('migrate', ['--force' => true] + $options);
            } catch (\Throwable) {
            }
            $this->assertStringNotContainsString('Відмова', Artisan::output());
        }
    }

    public function test_production_environment_lifts_the_guard_by_environment_not_by_name(): void
    {
        $this->pointAtDevShapedDatabase();
        $this->app['env'] = 'production';

        try {
            Artisan::call('migrate', ['--force' => true]);
        } catch (\Throwable) {
        }
        $this->assertStringNotContainsString('Відмова', Artisan::output(), 'production with a dev-shaped name is not refused');

        $this->app['env'] = 'staging';
        $this->assertSame(1, Artisan::call('migrate', ['--force' => true]), 'any other environment still is');
    }

    public function test_production_on_a_test_database_migrates_exactly_as_before(): void
    {
        $this->app['env'] = 'production';

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
    }

    public function test_the_git_listing_keeps_only_migration_files(): void
    {
        $output = " M database/migrations/2026_10_04_000016_move_shop_setting_name_to_translations.php\n"
            ."?? database/migrations/2026_10_04_000017_something_else.php\n"
            ."?? database/migrations/notes.txt\n"
            ." M app/Models/User.php\n";

        $this->assertSame([
            'database/migrations/2026_10_04_000016_move_shop_setting_name_to_translations.php',
            'database/migrations/2026_10_04_000017_something_else.php',
        ], Guarded::parseStatus($output));

        $this->assertSame([], Guarded::parseStatus(''));
    }

    /**
     * A name that is guarded but belongs to no database. The guard refuses before
     * connecting, so nothing is reached; a broken guard fails to connect instead of
     * reaching the real dev database.
     */
    private function pointAtDevShapedDatabase(): void
    {
        $connection = config('database.default');
        config(["database.connections.{$connection}.database" => 'mandrivnyk_app_m15_no_such_db']);
        DB::purge($connection);
    }

    private function writeMigration(string $dir, string $file, string $table): void
    {
        file_put_contents($dir.'/'.$file, <<<PHP
        <?php

        use Illuminate\\Database\\Migrations\\Migration;
        use Illuminate\\Database\\Schema\\Blueprint;
        use Illuminate\\Support\\Facades\\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
                Schema::create('{$table}', fn (Blueprint \$t) => \$t->id());
            }

            public function down(): void
            {
                Schema::dropIfExists('{$table}');
            }
        };
        PHP);
    }
}
