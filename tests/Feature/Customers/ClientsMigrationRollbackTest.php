<?php

namespace Tests\Feature\Customers;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-54: `down()` of the two client migrations, migrate -> rollback -> migrate,
 * via `--path`. Predecessors (tables that must survive the rollback):
 * orders, order_items, order_events, deposits, rental_bookings, locations.
 * No `RefreshDatabase`: DDL commits implicitly in MariaDB.
 */
class ClientsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_10_01_000009_create_clients_table',
        '2026_10_01_000010_create_client_legacy_links_table',
        '2026_10_02_000004_add_forward_foreign_keys',
    ];

    private const TABLES = ['clients', 'client_legacy_links'];

    private const PREDECESSORS = ['orders', 'order_items', 'order_events', 'deposits', 'rental_bookings', 'locations'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_the_client_tables_reproduces_the_schema(): void
    {
        Artisan::call('migrate');
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "$table before");
        }

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "$table must be gone after rollback");
        }
        foreach (self::PREDECESSORS as $table) {
            $this->assertTrue(Schema::hasTable($table), "rollback must not touch $table");
        }

        $exitCode = Artisan::call('migrate');
        $this->assertSame(0, $exitCode, Artisan::output());
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "$table must be back after re-migrating");
        }
    }
}
