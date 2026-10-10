<?php

namespace Tests\Feature\Rental;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-196: `down()` of the journal of sums and the `reason` of a refund, by file name. No `RefreshDatabase`
 * (DDL commits in MariaDB). Predecessors, named: the table of `2026_09_22_000011_create_rental_bookings_table`,
 * `rental_booking_refunds` of `2026_10_09_000003_add_force_majeure_to_rental` and the users table. The
 * rollback names only this file: the tables it touches stay.
 */
class PriceChangesMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const FILE = '2026_10_10_000001_create_rental_booking_price_changes';

    protected function tearDown(): void
    {
        try {
            Artisan::call('migrate');
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_journal_and_the_reason_go_and_come_back_and_the_refunds_table_stays(): void
    {
        Artisan::call('migrate');
        $this->assertTrue(Schema::hasTable('rental_booking_price_changes'));
        $this->assertTrue(Schema::hasColumn('rental_booking_refunds', 'reason'));

        $this->rollBackMigrationFiles([self::FILE]);

        $this->assertFalse(Schema::hasTable('rental_booking_price_changes'));
        $this->assertFalse(Schema::hasColumn('rental_booking_refunds', 'reason'));
        $this->assertTrue(Schema::hasTable('rental_booking_refunds'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame(0, DB::table('rental_booking_price_changes')->count(), 'a fresh journal is empty: nothing existed to fill it from');
        $this->assertTrue(Schema::hasColumn('rental_booking_refunds', 'reason'));
    }

    public function test_the_migration_refers_to_no_class_of_the_application(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::FILE.'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $this->assertStringNotContainsString('App\\', $code);
    }
}
