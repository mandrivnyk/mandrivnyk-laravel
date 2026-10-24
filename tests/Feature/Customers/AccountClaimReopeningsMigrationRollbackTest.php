<?php

namespace Tests\Feature\Customers;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-432: `down()` of the openings table and of `revoked_clients`, migrate -> rollback -> migrate. The claims and the attempts
 * (the trace of P-430) must survive: the openings are written beside them, never in place of them. No `RefreshDatabase`.
 */
class AccountClaimReopeningsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    protected function tearDown(): void
    {
        DB::table('account_claim_reopenings')->delete();
        DB::table('account_claim_attempts')->delete();
        DB::table('account_claims')->delete();
        DB::table('customer_accounts')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_removes_only_the_openings_and_the_record_of_the_undo(): void
    {
        Artisan::call('migrate');
        $now = now();
        $account = DB::table('customer_accounts')->insertGetId(['name' => 'Орест', 'email' => 'reopen-rollback@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('account_claim_attempts')->insert(['customer_account_id' => $account, 'phone_key' => '501110008', 'outcome' => 'wrong_fact', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('account_claim_reopenings')->insert(['customer_account_id' => $account, 'phone_key' => '501110008', 'kind' => 'number', 'after_attempt_id' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->assertTrue(Schema::hasColumn('account_claims', 'revoked_clients'));

        $this->rollBackMigrationFiles(['2026_10_23_000001_create_account_claim_reopenings']);

        $this->assertFalse(Schema::hasTable('account_claim_reopenings'));
        $this->assertFalse(Schema::hasColumn('account_claims', 'revoked_clients'));
        $this->assertTrue(Schema::hasTable('account_claims'));
        $this->assertSame(1, DB::table('account_claim_attempts')->count(), 'the guesses on record stand');
        $this->assertSame(1, DB::table('customer_accounts')->count());

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('account_claim_reopenings'));
        $this->assertTrue(Schema::hasColumn('account_claims', 'revoked_clients'));
    }
}
