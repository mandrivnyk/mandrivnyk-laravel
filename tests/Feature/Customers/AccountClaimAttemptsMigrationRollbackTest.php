<?php

namespace Tests\Feature\Customers;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-430: `down()` of the attempts table, migrate -> rollback -> migrate. The accounts and the claims must survive: the
 * trace of refused attempts is written beside them. No `RefreshDatabase`.
 */
class AccountClaimAttemptsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    protected function tearDown(): void
    {
        DB::table('account_claim_attempts')->delete();
        DB::table('customer_accounts')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_removes_only_the_attempts(): void
    {
        Artisan::call('migrate');
        $account = DB::table('customer_accounts')->insertGetId(['name' => 'Орест', 'email' => 'attempts-rollback@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('account_claim_attempts')->insert(['customer_account_id' => $account, 'phone_key' => '501110008', 'outcome' => 'wrong_fact', 'created_at' => now(), 'updated_at' => now()]);

        $this->rollBackMigrationFiles(['2026_10_22_000004_create_account_claim_attempts_table']);

        $this->assertFalse(Schema::hasTable('account_claim_attempts'));
        $this->assertTrue(Schema::hasTable('account_claims'));
        $this->assertSame(1, DB::table('customer_accounts')->count());

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('account_claim_attempts'));
    }
}
