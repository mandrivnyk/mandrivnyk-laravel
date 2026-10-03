<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-93: `down()` of the settings table proven on the test database, migrate ->
 * rollback -> migrate, by file name and not by step. No `RefreshDatabase`: DDL
 * commits implicitly in MariaDB. Restores the schema in tearDown.
 */
class ShopSettingsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_04_000009_create_rental_shop_settings_table'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rolling_back_and_remigrating_reproduces_the_table_and_the_starting_row(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('rental_shop_settings'));

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertFalse(Schema::hasTable('rental_shop_settings'));
        $this->assertTrue(Schema::hasTable('rental_settings'), 'the price rules table is not touched');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('rental_shop_settings'));
        $this->assertSame(1, DB::table('rental_shop_settings')->count());
        $this->assertSame('#100{$order.id}', DB::table('rental_shop_settings')->value('order_number_format'));
    }
}
