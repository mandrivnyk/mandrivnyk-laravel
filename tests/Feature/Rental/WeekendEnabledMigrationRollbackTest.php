<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-393: `down()` of the migration that brought `weekend_enabled` back, by file name. No
 * `RefreshDatabase` (DDL commits implicitly in MariaDB). The `down()` names no neighbouring column.
 */
class WeekendEnabledMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_20_000003_add_weekend_enabled_to_rental_shop_settings'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_the_column_is_there_on_by_default_and_rolls_back_cleanly(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasColumn('rental_shop_settings', 'weekend_enabled'));
        $this->assertSame(1, (int) DB::table('rental_shop_settings')->value('weekend_enabled'), 'the starting row is on, as production runs');

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertFalse(Schema::hasColumn('rental_shop_settings', 'weekend_enabled'));
        $this->assertSame(1, DB::table('rental_shop_settings')->count(), 'the row stays');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasColumn('rental_shop_settings', 'weekend_enabled'));
        $this->assertSame(1, (int) DB::table('rental_shop_settings')->value('weekend_enabled'));
    }
}
