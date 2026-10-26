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

        $this->guardSchemaIsLeftAsFound();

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

    /**
     * P-184: a rollback test must leave the schema as it found it. The test
     * that did not (it re-created `order_items` from the first migration and
     * left a later one marked as run) stayed green itself and broke whichever
     * test ran after it in the same process.
     *
     * The snapshot is taken here, before the first rollback, and compared when
     * the application is destroyed, which is after the test's own tearDown has
     * run `migrate`. The comparison is a snapshot, not a list of columns, so
     * there is no second home for what "the schema" means.
     *
     * P-500 adds the same for DATA: the rows the migrations seed are compared with the ones the schema dump
     * carries (see {@see SeededRows}), because a test here that updates one of them is not rolled back by
     * anything. The schema check above could not see it - the columns were all where they should be.
     */
    protected function guardSchemaIsLeftAsFound(): void
    {
        if ($this->schemaBeforeRollback !== null) {
            return;
        }

        $this->schemaBeforeRollback = static::schemaSnapshot();

        $this->beforeApplicationDestroyed(function () {
            Artisan::call('migrate');

            $this->assertSame(
                $this->schemaBeforeRollback,
                static::schemaSnapshot(),
                'P-184: the rollback test left the schema different from the one it found; '
                .'a test that runs after it in the same process will fail instead of this one',
            );

            $this->assertSame(
                [],
                SeededRows::differences(),
                'P-500: the database is left with seeded rows that differ from the schema dump. A rollback test has no '
                .'transaction (DDL commits), so what it writes into them stays for every test that runs in this '
                .'worker afterwards - or this test inherited it from one that did. Put the row back in tearDown.',
            );
        });
    }

    /**
     * Columns, indexes, foreign keys and the list of run migrations of the
     * current database, sorted so that the order of creation does not matter.
     *
     * @return list<string>
     */
    public static function schemaSnapshot(): array
    {
        $db = DB::getDatabaseName();

        $columns = DB::select(
            'select table_name t, column_name c, column_type ty, is_nullable n, column_default d, extra e
             from information_schema.columns where table_schema = ?', [$db]);
        $indexes = DB::select(
            'select table_name t, index_name i, group_concat(column_name order by seq_in_index) c, max(non_unique) u
             from information_schema.statistics where table_schema = ? group by table_name, index_name', [$db]);
        $keys = DB::select(
            'select k.table_name t, k.constraint_name n, group_concat(k.column_name order by k.ordinal_position) c,
                    k.referenced_table_name rt, r.delete_rule dr, r.update_rule ur
             from information_schema.key_column_usage k
             join information_schema.referential_constraints r
               on r.constraint_schema = k.constraint_schema and r.constraint_name = k.constraint_name and r.table_name = k.table_name
             where k.table_schema = ? group by k.table_name, k.constraint_name, k.referenced_table_name, r.delete_rule, r.update_rule', [$db]);

        $lines = fn (string $kind, array $rows) => array_map(
            fn ($row) => $kind.' '.implode(' | ', array_map(fn ($v) => (string) $v, array_values((array) $row))), $rows);

        $snapshot = [
            ...$lines('column', $columns),
            ...$lines('index', $indexes),
            ...$lines('foreign key', $keys),
            ...array_map(fn ($m) => 'migration '.$m, DB::table('migrations')->orderBy('migration')->pluck('migration')->all()),
        ];
        sort($snapshot);

        return $snapshot;
    }

    private ?array $schemaBeforeRollback = null;
}
