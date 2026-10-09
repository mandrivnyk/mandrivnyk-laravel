<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-50: `down()` of the order migrations proven on the test database,
 * migrate -> rollback -> migrate. Uses `--path`, not `--step`, so it does not
 * drift when newer migrations land. No `RefreshDatabase`: DDL commits
 * implicitly in MariaDB. Restores the schema in tearDown.
 *
 * P-184: two things were wrong with this test and both are fixed at the root.
 *
 * 1. It claimed to prove that the schema is reproduced and checked only that
 *    three tables exist. It now compares a snapshot of the whole schema taken
 *    before the rollback with one taken after the re-migration, so a column,
 *    an index, a foreign key or a migration row that does not come back turns
 *    this test red, not a stranger that happens to run later.
 * 2. The list of migrations to roll back was written by hand next to the
 *    migrations themselves, and the two had parted: a later migration made
 *    `order_items.catalogue_product_variant_id` nullable, was missing from the
 *    list, stayed marked as run, and never ran again after the table was
 *    re-created from the first migration. The list is now derived from the
 *    files: every migration that names an order table is in the chain. A
 *    migration that changes these tables without naming them is still caught,
 *    by the snapshot.
 */
class OrdersMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const TABLES = ['orders', 'order_items', 'order_events'];

    /**
     * Every migration file that names one of the order tables as a quoted
     * string, by file name without `.php`.
     *
     * @return list<string>
     */
    public static function chain(): array
    {
        $pattern = '/[\'"]('.implode('|', self::TABLES).')[\'"]/';

        $names = [];
        foreach (glob(database_path('migrations/*.php')) as $path) {
            if (preg_match($pattern, file_get_contents($path)) === 1) {
                $names[] = basename($path, '.php');
            }
        }
        sort($names);

        return $names;
    }

    protected function tearDown(): void
    {
        try {
            Artisan::call('migrate');
        } finally {
            parent::tearDown();
        }
    }

    public function test_rolling_back_and_remigrating_the_order_tables_reproduces_the_schema(): void
    {
        Artisan::call('migrate');
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "$table before");
        }
        $before = static::schemaSnapshot();

        $this->rollBackMigrationFiles(self::chain());
        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "$table must be gone after rollback");
        }
        $this->assertTrue(Schema::hasTable('rental_bookings'), 'rollback must not touch other tables');
        $this->assertTrue(Schema::hasTable('deposits'), 'rollback must not touch other tables');

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());

        $this->assertSame($before, static::schemaSnapshot(), 'the schema after re-migrating must be the one before the rollback');
    }

    public function test_the_chain_is_read_from_the_migrations_and_holds_the_ones_that_change_the_tables_later(): void
    {
        $chain = self::chain();

        foreach ([
            '2026_10_01_000003_create_orders_table',
            '2026_10_01_000004_create_order_items_table',
            '2026_10_01_000005_create_order_events_table',
            // P-184: the one that was missing from the hand-written list
            '2026_10_02_000001_make_order_catalogue_keys_nullable',
        ] as $required) {
            $this->assertContains($required, $chain);
        }

        foreach ($chain as $name) {
            $this->assertFileExists(database_path("migrations/{$name}.php"));
        }
    }
}
