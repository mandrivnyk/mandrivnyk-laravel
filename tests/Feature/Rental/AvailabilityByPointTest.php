<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Exceptions\UnitNotPinnable;
use App\Modules\Rental\Fleet\PinReasons;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-219 / ADR 0012, items 5 and 6: availability is counted per point, and only a customer-serving point issues.
 * Two locations exist only here, in the test; the data has one.
 */
class AvailabilityByPointTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private Location $shop;

    private Location $depot;

    private CatalogueProduct $tent;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));

        $this->shop = Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->depot = Location::create(['code' => 'depot', 'name' => 'Склад', 'role' => LocationRole::Storage, 'address' => 'Brovary', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function unit(string $no, Location $at): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no,
            'current_location_id' => $at->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function booking(Location $pickup): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $this->tent->id,
            'quantity' => 1, 'date_from' => '2030-03-05', 'date_to' => '2030-03-07',
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $pickup->id, 'return_location_id' => $pickup->id,
        ]);
    }

    private function free(?Location $point): array
    {
        return app(UnitAvailability::class)
            ->freeFor($this->tent->id, CarbonImmutable::parse('2030-03-05'), CarbonImmutable::parse('2030-03-07'), $point?->id)
            ->pluck('inventory_no')->all();
    }

    public function test_a_unit_in_storage_is_not_offered_to_a_customer_point_and_the_same_unit_in_a_customer_location_is(): void
    {
        $unit = $this->unit('T-1', $this->depot);
        $this->unit('T-2', $this->shop);

        $this->assertSame(['T-2'], $this->free($this->shop), 'the storage unit is not offered');

        $unit->update(['current_location_id' => $this->shop->id]);

        $this->assertSame(['T-1', 'T-2'], $this->free($this->shop), 'the same unit, now in a customer location, is offered');
    }

    public function test_a_unit_in_another_customer_location_is_not_offered_to_this_point(): void
    {
        $second = Location::create(['code' => 'kiosk', 'name' => 'Кіоск', 'role' => LocationRole::Customer, 'address' => 'Lviv', 'is_active' => true]);
        $this->unit('T-1', $second);
        $this->unit('T-2', $this->shop);

        $this->assertSame(['T-2'], $this->free($this->shop));
        $this->assertSame(['T-1'], $this->free($second));
    }

    public function test_naming_a_storage_point_offers_nothing_even_for_units_lying_there(): void
    {
        $this->unit('T-1', $this->depot);

        $this->assertSame([], $this->free($this->depot), 'storage keeps and does not issue');
    }

    public function test_with_no_point_named_the_list_is_the_one_from_before_the_point_existed(): void
    {
        $this->unit('T-1', $this->depot);
        $this->unit('T-2', $this->shop);

        $this->assertSame(['T-1', 'T-2'], $this->free(null), 'no point: every ready unit of the model, not an empty list');
    }

    public function test_a_booking_pins_only_a_unit_lying_at_its_pickup_point(): void
    {
        $inDepot = $this->unit('T-1', $this->depot);
        $inShop = $this->unit('T-2', $this->shop);
        $booking = $this->booking($this->shop);

        try {
            app(PinUnit::class)($booking, $inDepot, $this->manager);
            $this->fail('A unit from storage must not be pinned to a booking picked up at a customer point.');
        } catch (UnitNotPinnable) {
            // refused, as expected
        }
        $this->assertNotNull(app(PinUnit::class)($booking, $inShop, $this->manager));
    }

    public function test_the_pin_screen_says_why_a_unit_elsewhere_is_not_offered(): void
    {
        $this->unit('T-1', $this->depot);
        $this->unit('T-2', $this->shop);

        $found = app(PinReasons::class)->forBooking($this->booking($this->shop));

        $this->assertSame(['T-2'], $found['free']->pluck('inventory_no')->all());
        $this->assertCount(1, $found['refused']);
        $this->assertStringContainsString('T-1: лежить не в пункті видачі', array_values($found['refused'])[0]);
        $this->assertStringNotContainsString('зайнята', array_values($found['refused'])[0]);
    }
}
