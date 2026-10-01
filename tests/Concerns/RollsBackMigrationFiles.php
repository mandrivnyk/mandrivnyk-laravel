<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * P-49 (docs/tasks/P-49-step-debt.md): rolls back named migration files and
 * nothing else, so a rollback test does not depend on how many migrations
 * were written after the one it guards.
 *
 * This is deliberately not a "step counter": the caller names the files.
 *
 * Why the batch is touched: `migrate:rollback --path` without `--step` takes
 * only the *last batch* from the `migrations` table (`Migrator::getLast()`)
 * and then filters it by path. A file that sits in an older batch is silently
 * skipped and the command still exits 0. Every round trip a sibling test does
 * (rollback, then `migrate`) creates a newer batch, so which batch a file is
 * in depends on test order. The helper therefore moves the named rows into a
 * fresh last batch first. That changes bookkeeping on the test database only.
 */
trait RollsBackMigrationFiles
{
    /**
     * @param  list<string>  $migrations  file names without `.php`, the file's own migration and any later
     *                                    migration whose `down()` or schema is tied to it
     */
    protected function rollBackMigrationFiles(array $migrations): int
    {
        Artisan::call('migrate');

        $ran = DB::table('migrations')->whereIn('migration', $migrations)->count();
        $this->assertSame(count($migrations), $ran, 'every named migration must have run before it is rolled back');

        DB::table('migrations')
            ->whereIn('migration', $migrations)
            ->update(['batch' => (int) DB::table('migrations')->max('batch') + 1]);

        $exit = Artisan::call('migrate:rollback', [
            '--path' => array_map(fn (string $name) => "database/migrations/{$name}.php", $migrations),
        ]);
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertSame(0, DB::table('migrations')->whereIn('migration', $migrations)->count(), 'every named migration must be rolled back');

        return $exit;
    }
}
