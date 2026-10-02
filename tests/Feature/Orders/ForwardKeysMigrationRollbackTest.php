<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-62: `down()` drops the three keys and only them; the indexes that back
 * them stay as they were (P-35: MariaDB refuses to drop an index that
 * supports a key as a separate step). No RefreshDatabase: DDL commits
 * implicitly in MariaDB.
 */
class ForwardKeysMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_02_000004_add_forward_foreign_keys'];

    private const COLUMNS = ['orders' => 'customer_id', 'rental_bookings' => 'order_id', 'deposits' => 'order_id'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    /** @return array<string, list<string>> */
    private function indexes(string $table): array
    {
        return collect(Schema::getIndexes($table))->mapWithKeys(fn ($i) => [$i['name'] => $i['columns']])->sortKeys()->all();
    }

    /** @return array<string, string> */
    private function keys(string $table, string $column): array
    {
        return collect(Schema::getForeignKeys($table))
            ->filter(fn ($fk) => $fk['columns'] === [$column])
            ->mapWithKeys(fn ($fk) => [$fk['foreign_table'] => strtoupper($fk['on_delete'])])->all();
    }

    public function test_rollback_drops_only_the_keys_and_leaves_the_indexes(): void
    {
        Artisan::call('migrate');
        $before = [];
        foreach (self::COLUMNS as $table => $column) {
            $this->assertNotSame([], $this->keys($table, $column), "$table.$column key before");
            $before[$table] = $this->indexes($table);
        }

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        foreach (self::COLUMNS as $table => $column) {
            $this->assertSame([], $this->keys($table, $column), "$table.$column key after rollback");
            $this->assertSame($before[$table], $this->indexes($table), "$table indexes after rollback");
        }
        $this->assertSame(0, DB::table('migrations')->whereIn('migration', self::MIGRATIONS)->count());

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $this->assertSame(['clients' => 'RESTRICT'], $this->keys('orders', 'customer_id'));
        $this->assertSame(['orders' => 'CASCADE'], $this->keys('rental_bookings', 'order_id'));
        $this->assertSame(['orders' => 'CASCADE'], $this->keys('deposits', 'order_id'));
        foreach (self::COLUMNS as $table => $column) {
            $this->assertSame($before[$table], $this->indexes($table), "$table indexes after re-migrating");
        }
    }
}
