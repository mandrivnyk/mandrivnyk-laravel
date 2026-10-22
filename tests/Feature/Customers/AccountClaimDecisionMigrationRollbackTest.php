<?php

namespace Tests\Feature\Customers;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-431: `down()` of the decision columns, migrate -> rollback -> migrate. The claims must survive with everything they had
 * before the manager could decide. No `RefreshDatabase`.
 */
class AccountClaimDecisionMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    protected function tearDown(): void
    {
        DB::table('account_claims')->delete();
        DB::table('customer_accounts')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_removes_only_the_decision_columns(): void
    {
        Artisan::call('migrate');
        $account = DB::table('customer_accounts')->insertGetId(['name' => 'Орест', 'email' => 'decision-rollback@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('account_claims')->insert(['customer_account_id' => $account, 'phone_key' => '501110008', 'disposition' => 'manager', 'outcome' => 'referred', 'resolution' => 'refused', 'created_at' => now(), 'updated_at' => now()]);

        $this->rollBackMigrationFiles(['2026_10_22_000005_add_manager_decision_to_account_claims']);

        foreach (['resolution', 'resolution_reason', 'resolved_clients', 'resolved_at', 'resolved_by_id'] as $column) {
            $this->assertFalse(Schema::hasColumn('account_claims', $column), $column);
        }
        $this->assertSame(1, DB::table('account_claims')->count());
        $this->assertSame('manager', DB::table('account_claims')->value('disposition'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasColumn('account_claims', 'resolved_by_id'));
    }
}
