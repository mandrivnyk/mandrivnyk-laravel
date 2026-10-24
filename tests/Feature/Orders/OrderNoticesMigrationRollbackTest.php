<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-382: `down()` of the migration that creates `order_notices`, by file name. No `RefreshDatabase` (DDL commits
 * in MariaDB); the schema is restored in tearDown. The table depends only on `orders`, which stays.
 */
class OrderNoticesMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const FILE = '2026_10_19_000003_create_order_notices_table';

    protected function tearDown(): void
    {
        try {
            Artisan::call('migrate');
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_table_goes_and_comes_back_empty(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('order_notices'));

        $this->rollBackMigrationFiles(['2026_10_24_000001_let_order_notices_hold_account_letters', self::FILE]); // P-439: the later migration alters this table, so it goes first
        $this->assertFalse(Schema::hasTable('order_notices'));
        $this->assertTrue(Schema::hasTable('orders'), 'the orders stay');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('order_notices'));
    }
}
