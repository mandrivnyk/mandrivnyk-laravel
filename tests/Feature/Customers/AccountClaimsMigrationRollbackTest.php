<?php

namespace Tests\Feature\Customers;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-426: `down()` of the claims table, migrate -> rollback -> migrate. The links the checkout made and the accounts
 * must survive it: the claim is an act written beside them, and without it they stand as they stood. No `RefreshDatabase`.
 */
class AccountClaimsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    protected function tearDown(): void
    {
        DB::table('customer_account_client')->delete();
        DB::table('account_claims')->delete();
        DB::table('customer_accounts')->delete();
        DB::table('clients')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_removes_the_claims_and_the_pointer_and_keeps_the_links_and_accounts(): void
    {
        Artisan::call('migrate');
        $client = DB::table('clients')->insertGetId(['name' => 'Вигаданий', 'phone_key' => '501110008', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $account = DB::table('customer_accounts')->insertGetId(['name' => 'Орест', 'email' => 'rollback@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customer_account_client')->insert(['customer_account_id' => $account, 'client_id' => $client, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue(Schema::hasColumn('customer_account_client', 'claim_id'));

        $this->rollBackMigrationFiles(['2026_10_22_000003_create_account_claims_table', '2026_10_22_000005_add_manager_decision_to_account_claims', '2026_10_23_000001_create_account_claim_reopenings']);

        $this->assertFalse(Schema::hasTable('account_claims'));
        $this->assertFalse(Schema::hasColumn('customer_account_client', 'claim_id'));
        $this->assertSame(1, DB::table('customer_account_client')->where('client_id', $client)->count(), 'the checkout\'s link stands');
        $this->assertSame(1, DB::table('customer_accounts')->count());
        $this->assertSame(1, DB::table('clients')->count());

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('account_claims'));
        $this->assertTrue(Schema::hasColumn('customer_account_client', 'claim_id'));
    }
}
