<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-392: `down()` of the migration that dropped the five weekend columns, by file name. No
 * `RefreshDatabase` (DDL commits implicitly in MariaDB); rows made here go in tearDown.
 */
class WeekendColumnsMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_20_000002_drop_the_weekend_columns_from_rental_settings'];

    private const WEEKEND = [
        'weekend_enabled', 'weekend_pickup_weekday', 'weekend_return_weekday',
        'weekend_billed_days', 'weekend_tier_day',
    ];

    protected function tearDown(): void
    {
        Artisan::call('migrate');
        DB::table('rental_settings')->delete();

        parent::tearDown();
    }

    public function test_the_columns_are_gone_and_the_closed_days_stay(): void
    {
        Artisan::call('migrate');

        foreach (self::WEEKEND as $column) {
            $this->assertFalse(Schema::hasColumn('rental_settings', $column), $column);
        }
        $this->assertTrue(Schema::hasColumn('rental_settings', 'blocked_dates'), 'closed days are data');
        $this->assertSame(['id', 'blocked_dates', 'created_at', 'updated_at'], Schema::getColumnListing('rental_settings'));
    }

    public function test_rolling_back_restores_the_five_with_productions_values_and_keeps_the_rows(): void
    {
        Artisan::call('migrate');
        DB::table('rental_settings')->insert([
            'blocked_dates' => '["2031-05-01"]',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        foreach (self::WEEKEND as $column) {
            $this->assertTrue(Schema::hasColumn('rental_settings', $column), $column);
        }
        $row = DB::table('rental_settings')->first();
        $this->assertSame(
            [1, 5, 1, 2, 2],
            [(int) $row->weekend_enabled, (int) $row->weekend_pickup_weekday, (int) $row->weekend_return_weekday, (int) $row->weekend_billed_days, (int) $row->weekend_tier_day],
            'the defaults are the values production runs on'
        );
        $this->assertSame('["2031-05-01"]', $row->blocked_dates, 'the closed days survived the rollback');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertFalse(Schema::hasColumn('rental_settings', 'weekend_tier_day'));
        $this->assertSame(1, DB::table('rental_settings')->count());
    }
}
