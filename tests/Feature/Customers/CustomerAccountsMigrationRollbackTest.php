<?php

namespace Tests\Feature\Customers;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-423: `down()` of the account tables, migrate -> rollback -> migrate. `clients` must survive it untouched:
 * the account points at the book of clients and never the other way round. No `RefreshDatabase` (DDL commits).
 */
class CustomerAccountsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const TABLES = ['customer_accounts', 'customer_account_password_reset_tokens', 'customer_account_client'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_the_account_tables_leaves_clients_alone(): void
    {
        Artisan::call('migrate');
        $clients = Schema::getColumnListing('clients');
        $users = Schema::getColumnListing('users');
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "$table before");
        }

        // P-428: orders keeps a key to the accounts, so its migration goes with them; P-426: so does the claims table
        $this->rollBackMigrationFiles(['2026_10_22_000001_create_customer_accounts_tables', '2026_10_22_000002_add_placed_by_account_to_orders', '2026_10_22_000003_create_account_claims_table', '2026_10_22_000004_create_account_claim_attempts_table', '2026_10_22_000005_add_manager_decision_to_account_claims', '2026_10_23_000001_create_account_claim_reopenings', '2026_10_24_000001_let_order_notices_hold_account_letters']);
        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "$table must be gone after rollback");
        }
        $this->assertSame($clients, Schema::getColumnListing('clients'));
        $this->assertSame($users, Schema::getColumnListing('users'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "$table must be back after re-migrating");
        }
    }
}
