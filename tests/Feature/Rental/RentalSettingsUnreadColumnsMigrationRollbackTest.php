<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-392: `down()` of the migration that dropped three unread columns, by file name. No
 * `RefreshDatabase` (DDL commits implicitly in MariaDB); rows made here go in tearDown.
 */
class RentalSettingsUnreadColumnsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_20_000001_drop_unread_columns_from_rental_settings'];

    private const DEAD = ['min_rental_days', 'min_lead_days', 'max_advance_days'];

    protected function tearDown(): void
    {
        Artisan::call('migrate');
        DB::table('rental_settings')->delete();

        parent::tearDown();
    }

    public function test_the_columns_are_gone_and_the_rest_of_the_table_stays(): void
    {
        Artisan::call('migrate');

        foreach (self::DEAD as $column) {
            $this->assertFalse(Schema::hasColumn('rental_settings', $column), $column);
        }
        $this->assertTrue(Schema::hasColumn('rental_settings', 'blocked_dates'));
        $this->assertTrue(Schema::hasColumn('catalogue_products', 'min_rental_days'), 'the product column of the same name is another column');
    }

    public function test_rolling_back_restores_the_columns_with_the_production_values_and_keeps_the_rows(): void
    {
        Artisan::call('migrate');
        DB::table('rental_settings')->insert([
            'weekend_enabled' => 1, 'weekend_pickup_weekday' => 5, 'weekend_return_weekday' => 1,
            'weekend_billed_days' => 2, 'weekend_tier_day' => 2, 'blocked_dates' => '["2031-05-01"]',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        foreach (self::DEAD as $column) {
            $this->assertTrue(Schema::hasColumn('rental_settings', $column), $column);
        }
        $row = DB::table('rental_settings')->first();
        $this->assertSame([1, 0, 0], [(int) $row->min_rental_days, (int) $row->min_lead_days, (int) $row->max_advance_days]);
        $this->assertSame('["2031-05-01"]', $row->blocked_dates);

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertFalse(Schema::hasColumn('rental_settings', 'min_lead_days'));
        $this->assertSame(1, DB::table('rental_settings')->count());
    }
}
