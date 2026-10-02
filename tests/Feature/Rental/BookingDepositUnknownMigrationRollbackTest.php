<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-58: `down()` of the nullable-deposit migration, proven on the test
 * database by file name (`RollsBackMigrationFiles`), not `--step`. The list is
 * the one file: it is the newest migration touching `rental_bookings`, and no
 * later migration depends on its shape.
 *
 * No `RefreshDatabase`: DDL commits implicitly in MariaDB. The rows made here
 * (bookings, one product, one location) are deleted in tearDown, because other
 * tests count products, and the schema is restored.
 */
class BookingDepositUnknownMigrationRollbackTest extends TestCase
{
    use CreatesRealOrder;
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_10_01_000011_make_rental_bookings_deposit_amount_nullable',
    ];

    protected function tearDown(): void
    {
        $this->deleteFixtureOrders();
        DB::table('catalogue_products')->where('slug', 'p58-rollback')->delete();
        DB::table('locations')->where('code', 'p58-loc')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function fixtureOrderId(): int
    {
        return (int) (DB::table('orders')->join('clients', 'clients.id', '=', 'orders.customer_id')
            ->where('clients.name', self::FIXTURE_CLIENT)->value('orders.id') ?? $this->realOrderId());
    }

    private function nullable(): bool
    {
        return (bool) collect(Schema::getColumns('rental_bookings'))->firstWhere('name', 'deposit_amount')['nullable'];
    }

    private function insertBooking(?string $deposit): void
    {
        $location = Location::firstOrCreate(['code' => 'p58-loc'], ['name' => 'P58', 'role' => LocationRole::Customer, 'address' => 'P58', 'is_active' => true]);
        $product = CatalogueProduct::firstOrCreate(['slug' => 'p58-rollback'], ['max_quantity' => 5, 'servicing_days' => 1]);

        RentalBooking::create([
            'order_id' => $this->fixtureOrderId(),
            'catalogue_product_id' => $product->id,
            'quantity' => 1, 'date_from' => '2026-10-10', 'date_to' => '2026-10-11',
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'deposit_amount' => $deposit,
            'status' => BookingStatus::Request, 'channel' => 'site',
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
        ]);
    }

    public function test_rolling_back_and_remigrating_restores_not_null_and_back(): void
    {
        Artisan::call('migrate');
        $this->assertTrue($this->nullable(), 'nullable after migrate');

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertFalse($this->nullable(), 'NOT NULL again after rollback');
        $type = collect(Schema::getColumns('rental_bookings'))->firstWhere('name', 'deposit_amount')['type'];
        $this->assertSame('decimal(15,2)', $type);

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue($this->nullable(), 'nullable again after re-migrating');
    }

    public function test_rollback_refuses_while_unknown_deposits_exist_and_changes_nothing(): void
    {
        Artisan::call('migrate');
        $this->insertBooking(null);
        $this->insertBooking('0');

        try {
            $this->rollBackMigrationFiles(self::MIGRATIONS);
            $this->fail('rollback must refuse with null deposits present');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 rental_bookings rows', $e->getMessage());
        }

        $this->assertTrue($this->nullable(), 'schema untouched by the refused rollback');
        $this->assertSame(2, DB::table('rental_bookings')->where('order_id', $this->fixtureOrderId())->count(), 'no row deleted');
        $this->assertSame(1, DB::table('rental_bookings')->where('order_id', $this->fixtureOrderId())->whereNull('deposit_amount')->count(), 'null not turned into 0');
    }

    public function test_rollback_succeeds_once_no_deposit_is_unknown(): void
    {
        Artisan::call('migrate');
        $this->insertBooking('0');
        $this->insertBooking('500');

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $this->assertFalse($this->nullable());
        $this->assertSame(2, DB::table('rental_bookings')->where('order_id', $this->fixtureOrderId())->count());
    }
}
