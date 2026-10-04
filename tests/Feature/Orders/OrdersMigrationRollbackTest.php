<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-50: `down()` of the three order migrations proven on the test database,
 * migrate -> rollback -> migrate. Uses `--path`, not `--step`, so it does not
 * drift when newer migrations land. No `RefreshDatabase`: DDL commits
 * implicitly in MariaDB. Restores the schema in tearDown.
 */
class OrdersMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_10_01_000003_create_orders_table',
        '2026_10_01_000004_create_order_items_table',
        '2026_10_01_000005_create_order_events_table',
        '2026_10_02_000004_add_forward_foreign_keys',
        '2026_10_02_000005_extend_order_events',
        // P-98: adds a column to `orders`, so it goes down with the table.
        '2026_10_04_000010_add_number_to_orders_table',
        // P-100: tied to the one above, so it goes down with it.
        '2026_10_04_000011_make_order_number_nullable',
    ];

    private const TABLES = ['orders', 'order_items', 'order_events'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_the_order_tables_reproduces_the_schema(): void
    {
        Artisan::call('migrate');
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "$table before");
        }

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "$table must be gone after rollback");
        }
        $this->assertTrue(Schema::hasTable('rental_bookings'), 'rollback must not touch other tables');
        $this->assertTrue(Schema::hasTable('deposits'), 'rollback must not touch other tables');

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "$table must be back after re-migrating");
        }
    }
}
