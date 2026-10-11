<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-58: `rental_bookings.deposit_amount` is null (unknown), 0 (no deposit was
 * taken, ADR 0014) or a sum, and the three must read back as three different
 * values. Null must not become 0 in the model cast or in the database.
 */
class BookingDepositUnknownTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private function booking(array $attributes): RentalBooking
    {
        $location = Location::first() ?? Location::create(['code' => 'p58-loc', 'name' => 'P58', 'role' => LocationRole::Customer, 'address' => 'P58', 'is_active' => true]);
        $product = CatalogueProduct::first() ?? CatalogueProduct::create(['slug' => 'p58-'.uniqid(), 'servicing_days' => 1]);

        return RentalBooking::create($attributes + [
            'order_id' => $this->realOrderId(),
            'catalogue_product_id' => $product->id,
            'quantity' => 1,
            'date_from' => '2026-10-10',
            'date_to' => '2026-10-12',
            'billed_days' => 2,
            'is_weekend' => false,
            'unit_price' => 100,
            'total_price' => 200,
            'status' => BookingStatus::Request,
            'channel' => 'site',
            'pickup_location_id' => $location->id,
            'return_location_id' => $location->id,
        ]);
    }

    public function test_null_zero_and_a_sum_are_stored_and_read_back_as_three_different_values(): void
    {
        $unknown = $this->booking(['deposit_amount' => null]);
        $none = $this->booking(['deposit_amount' => 0]);
        $sum = $this->booking(['deposit_amount' => 500]);

        $this->assertNull(RentalBooking::find($unknown->id)->deposit_amount, 'unknown must stay null through the model');
        $this->assertSame('0.00', RentalBooking::find($none->id)->deposit_amount);
        $this->assertSame('500.00', RentalBooking::find($sum->id)->deposit_amount);

        // The database itself, not only the cast.
        $raw = DB::table('rental_bookings')->pluck('deposit_amount', 'id');
        $this->assertNull($raw[$unknown->id], 'the database must keep null as null');
        $this->assertEquals(0, $raw[$none->id]);
        $this->assertNotNull($raw[$none->id], 'zero must not turn into null');
        $this->assertEquals(500, $raw[$sum->id]);

        $this->assertSame(1, RentalBooking::whereNull('deposit_amount')->count());
        $this->assertSame(1, RentalBooking::where('deposit_amount', 0)->count());
    }

    public function test_omitting_the_deposit_does_not_become_zero(): void
    {
        // No column default: an unstated deposit is unknown, never 0.
        $id = DB::table('rental_bookings')->insertGetId([
            'order_id' => $this->realOrderId(),
            'catalogue_product_id' => ($this->booking(['deposit_amount' => 1]))->catalogue_product_id,
            'quantity' => 1, 'date_from' => '2026-10-10', 'date_to' => '2026-10-11',
            'billed_days' => 1, 'is_weekend' => 0, 'unit_price' => 1, 'total_price' => 1,
            'status' => 'request', 'channel' => 'site',
            'pickup_location_id' => Location::first()->id,
            'return_location_id' => Location::first()->id,
        ]);

        $this->assertNull(DB::table('rental_bookings')->where('id', $id)->value('deposit_amount'));
    }

    public function test_only_the_deposit_column_changed_shape(): void
    {
        $columns = collect(Schema::getColumns('rental_bookings'))->keyBy('name');

        $this->assertTrue($columns['deposit_amount']['nullable']);
        $this->assertSame('decimal(15,2)', $columns['deposit_amount']['type']);
        $this->assertContains($columns['deposit_amount']['default'], [null, 'NULL'], 'no default may be added');

        $notNull = ['order_id', 'quantity', 'date_from', 'date_to', 'billed_days',
            'is_weekend', 'unit_price', 'total_price', 'status', 'pickup_location_id', 'return_location_id'];
        foreach ($notNull as $name) {
            $this->assertFalse($columns[$name]['nullable'], "rental_bookings.{$name} must stay NOT NULL");
        }
        $this->assertTrue($columns['channel']['nullable'], 'P-221: channel is nullable, not named means unknown');
        $this->assertTrue($columns['legacy_id']['nullable']);
        $this->assertSame('decimal(15,4)', $columns['unit_price']['type']);
        $this->assertSame('decimal(15,4)', $columns['total_price']['type']);
    }
}
