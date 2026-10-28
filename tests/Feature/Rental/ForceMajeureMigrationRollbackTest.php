<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-183: `down()` of the migration that adds the kind of a cancellation, the refunds and the offers, by
 * file name. No `RefreshDatabase` (DDL commits in MariaDB); the schema is restored in tearDown.
 *
 * Predecessors, named: the column sits on the table of `2026_09_22_000011_create_rental_bookings_table`,
 * the new tables point at it and at `0001_01_01_000000_create_users_table`. The `down()` leans on none of them.
 * P-196's migration (`reason` on the refunds, the journal of sums) is rolled back with it: its column lives in a table this one drops.
 */
class ForceMajeureMigrationRollbackTest extends TestCase
{
    use CreatesRealOrder;
    use RollsBackMigrationFiles;

    private const FILE = '2026_10_09_000003_add_force_majeure_to_rental';

    /** P-196 adds a column to `rental_booking_refunds` and a table pointing at the bookings: it goes first, or re-running this file would leave it dangling. */
    private const LATER = '2026_10_10_000001_create_rental_booking_price_changes';

    protected function tearDown(): void
    {
        try {
            Artisan::call('migrate');
            $this->deleteFixtureOrders();
            DB::table('catalogue_products')->where('slug', 'p183-tent')->delete();
            DB::table('locations')->where('code', 'p183')->delete();
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_column_and_both_tables_go_and_come_back_and_the_booking_survives(): void
    {
        Artisan::call('migrate');
        $order = $this->realOrderId();
        $location = Location::create(['code' => 'p183', 'name' => 'x', 'role' => LocationRole::Customer, 'address' => 'x', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'p183-tent', 'servicing_days' => 1, 'tracks_units' => true]);
        $booking = RentalBooking::create([
            'order_id' => $order, 'catalogue_product_id' => $product->id, 'quantity' => 1, 'date_from' => '2026-10-05', 'date_to' => '2026-10-07',
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1, 'status' => 'cancelled', 'cancellation_kind' => 'force_majeure',
            'channel' => 'site', 'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
        ]);
        $this->assertTrue(Schema::hasColumn('rental_bookings', 'cancellation_kind'));
        $this->assertTrue(Schema::hasTable('rental_booking_refunds'));
        $this->assertTrue(Schema::hasTable('rental_booking_offers'));

        $this->rollBackMigrationFiles([self::LATER, self::FILE]);

        $this->assertFalse(Schema::hasColumn('rental_bookings', 'cancellation_kind'));
        $this->assertFalse(Schema::hasTable('rental_booking_refunds'));
        $this->assertFalse(Schema::hasTable('rental_booking_offers'));
        $this->assertTrue(Schema::hasTable('rental_bookings'));
        $this->assertSame('cancelled', DB::table('rental_bookings')->where('id', $booking->id)->value('status'), 'the booking survives, only the kind is gone');

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasColumn('rental_bookings', 'cancellation_kind'));
        $this->assertNull(DB::table('rental_bookings')->where('id', $booking->id)->value('cancellation_kind'), 'the kind is data the rollback dropped: it does not come back');
    }

    public function test_it_rolls_back_together_with_the_users_and_bookings_it_points_at(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([self::LATER, self::FILE]);
        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue(Schema::hasTable('rental_booking_offers'));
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
