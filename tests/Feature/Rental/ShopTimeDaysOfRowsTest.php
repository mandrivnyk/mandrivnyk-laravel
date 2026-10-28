<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\DispatchUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-237: a row that says "the day it happened" (`planned_from`/`planned_to` of a road) holds the day at the point,
 * while the moment beside it (`actual_from`) stays in UTC.
 */
class ShopTimeDaysOfRowsTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        try {
            $this->travelBack();
        } finally {
            parent::tearDown();
        }
    }

    public function test_a_dispatch_at_half_past_midnight_at_the_point_gets_the_points_day_and_a_utc_moment(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-02-05 22:30:00 UTC'));
        $location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $manager = User::factory()->fullAccess()->create();
        $tent = CatalogueProduct::create(['slug' => 'tent-a', 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $tent->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 1, 'weekend_mode' => null]);
        $tariff->tiers()->create(['day' => 1, 'price' => 500]);
        $unit = FleetUnit::create(['catalogue_product_id' => $tent->id, 'inventory_no' => 'T-1', 'size' => null, 'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01']);
        $booking = RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $tent->id, 'quantity' => 1, 'date_from' => '2030-02-10', 'date_to' => '2030-02-13',
            'billed_days' => 3, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 3, 'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
        ]);

        app(DispatchUnit::class)($booking, $unit, $manager);

        $road = Occupancy::where('fleet_unit_id', $unit->id)->where('cause', OccupancyCause::TransitOut->value)->sole();
        $this->assertSame('2030-02-06', $road->planned_from->toDateString());
        $this->assertSame('2030-02-06', $road->planned_to->toDateString());
        $this->assertSame('2030-02-05 22:30:00', $road->getRawOriginal('actual_from'));
    }
}
