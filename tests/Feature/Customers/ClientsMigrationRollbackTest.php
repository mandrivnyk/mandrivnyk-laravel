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
        '2026_10_03_000002_add_email_to_clients_table',
        '2026_10_14_000001_create_client_events_table', // P-278: holds a key to `clients`, goes first
        '2026_10_22_000001_create_customer_accounts_tables', // P-423: `customer_account_client` holds a key to `clients`, goes first
        '2026_10_22_000002_add_placed_by_account_to_orders', // P-428: `orders` holds a key to the accounts, so it goes before them
        '2026_10_22_000003_create_account_claims_table', // P-426: `customer_account_client.claim_id` points at the claims, so it goes before them
        '2026_10_22_000004_create_account_claim_attempts_table', // P-430: holds a key to the accounts, so it goes before them
        '2026_10_22_000005_add_manager_decision_to_account_claims', // P-431: columns of the claims, so they go before the claims
        '2026_10_23_000001_create_account_claim_reopenings', // P-432: holds keys to the accounts and the claims, so it goes before them
        '2026_10_24_000001_let_order_notices_hold_account_letters', // P-439: `order_notices.customer_account_id` holds a key to the accounts, so it goes before them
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

    /** P-94: the e-mail migration alone is undone without touching the rest of `clients`. */
    public function test_rolling_back_only_the_email_migration_drops_only_that_column(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasColumn('clients', 'email'));
        $before = array_values(array_diff(Schema::getColumnListing('clients'), ['email']));

        $this->rollBackMigrationFiles(['2026_10_03_000002_add_email_to_clients_table']);

        $this->assertFalse(Schema::hasColumn('clients', 'email'));
        $this->assertSame($before, Schema::getColumnListing('clients'));

        Artisan::call('migrate');
        $this->assertTrue(Schema::hasColumn('clients', 'email'));
    }
}
