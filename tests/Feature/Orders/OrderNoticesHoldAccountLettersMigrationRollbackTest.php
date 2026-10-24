<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-439: `down()` of the migration that lets `order_notices` hold the letters of an account takes the column away
 * and makes `order_id` required again (the rows without an order go with it); `up()` brings both back.
 */
class OrderNoticesHoldAccountLettersMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const FILE = '2026_10_24_000001_let_order_notices_hold_account_letters';

    protected function tearDown(): void
    {
        try {
            Artisan::call('migrate');
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_column_goes_and_comes_back_and_the_order_is_required_again_in_between(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasColumn('order_notices', 'customer_account_id'));

        $this->rollBackMigrationFiles([self::FILE]);
        $this->assertFalse(Schema::hasColumn('order_notices', 'customer_account_id'));
        $column = collect(Schema::getColumns('order_notices'))->firstWhere('name', 'order_id');
        $this->assertFalse($column['nullable'], 'order_id is required again');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasColumn('order_notices', 'customer_account_id'));
        $this->assertTrue(collect(Schema::getColumns('order_notices'))->firstWhere('name', 'order_id')['nullable']);
    }
}
