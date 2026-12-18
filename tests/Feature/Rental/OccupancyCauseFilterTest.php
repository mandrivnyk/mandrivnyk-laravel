<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\ConfirmArrival;
use App\Modules\Rental\Actions\DispatchUnit;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-198: BookingIssuanceResource keeps the rows of a booking that are "booking" apart from the road rows of P-195,
 * in four places. Each test below stands for ONE of them and is red when only that one filter is taken off:
 *
 *  1. pinnedUnits()   (`cause === Booking && actual_from === null`)       the "Закріплено, не видано" cell
 *  2. issuedUnits()   (`cause === Booking && actual_from !== null`)       the send-back button, the unpin modal's "видана" lines
 *  3. unpinAction()   visible()      (`cause === Booking && actual_to === null`)  the "Зняти закріплення" button
 *  4. the "Видані одиниці" column    (`cause === Booking && actual_from !== null`) the cell of issued units
 *
 * Place 1 is the odd one: no action writes a road row without `actual_from`, so the test builds that row by hand.
 * Place 4 is not seen by an OPEN road (the column merges roads in anyway); it is the road already CONFIRMED that it
 * would show as issued, so that is what its test uses.
 */
class OccupancyCauseFilterTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private Location $location;

    private User $manager;

    private CatalogueProduct $tent;

    private FleetUnit $road;

    private RentalBooking $booking;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->travelTo('2026-10-05 10:00:00');
        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
        $this->road = $this->makeUnit('ROAD-1');
        $this->booking = RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $this->tent->id,
            'quantity' => 1, 'date_from' => '2026-10-06', 'date_to' => '2026-10-08',
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function makeUnit(string $no): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function page()
    {
        return Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid');
    }

    public function test_place_1_pinned_units_ignores_a_road_row_that_looks_like_a_pin(): void
    {
        Occupancy::create([
            'catalogue_product_id' => $this->tent->id, 'fleet_unit_id' => $this->road->id, 'location_id' => $this->location->id,
            'cause' => OccupancyCause::TransitOut, 'booking_id' => $this->booking->id,
            'planned_from' => '2026-10-05', 'planned_to' => '2026-10-05', 'actual_from' => null,
        ]);

        $this->page()->assertSee('нічого не закріплено')->assertDontSee('П ROAD-1');
    }

    public function test_place_2_issued_units_does_not_count_a_road_as_issued(): void
    {
        $pinned = $this->makeUnit('PIN-1');
        app(PinUnit::class)($this->booking, $pinned, $this->manager);
        app(DispatchUnit::class)($this->booking, $this->road, $this->manager);

        // the send-back button is offered for issued units only
        $this->page()->assertActionHidden(TestAction::make('sendBack')->table($this->booking));
        $html = $this->get(BookingIssuanceResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Клієнт відправив назад', $html);

        // and the unpin modal names an issued unit as "not to be unpinned"; a road is not one
        $this->page()->mountAction(TestAction::make('unpin')->table($this->booking))
            ->assertMountedActionModalSee('PIN-1')
            ->assertMountedActionModalDontSee('ROAD-1: видана');
    }

    public function test_place_3_the_unpin_button_is_not_offered_for_a_booking_with_only_a_road(): void
    {
        app(DispatchUnit::class)($this->booking, $this->road, $this->manager);

        $this->page()->assertActionHidden(TestAction::make('unpin')->table($this->booking));
        $html = $this->get(BookingIssuanceResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Зняти закріплення', $html);
    }

    public function test_place_4_the_issued_column_forgets_a_road_once_the_arrival_is_confirmed(): void
    {
        app(DispatchUnit::class)($this->booking, $this->road, $this->manager);
        $this->page()->assertSee('ROAD-1 (у дорозі)');

        app(ConfirmArrival::class)($this->road, $this->manager);

        $this->page()->assertSee('ще не видано')->assertDontSee('ROAD-1');
    }

    /**
     * Two more readers that assume `booking` and show a thing as issued/out (found by P-198, not part of the four):
     * the day panel of the board (`OccupancyGrid::assignedUnits`) and the "На руках" column of the unit list.
     */
    public function test_the_board_day_panel_does_not_name_a_road_among_the_issued_units(): void
    {
        $issued = $this->makeUnit('OUT-1');
        app(IssueUnit::class)($this->booking, $issued, $this->manager);
        app(DispatchUnit::class)($this->booking, $this->road, $this->manager);

        $row = app(OccupancyGrid::class)->bookingsOn($this->tent->id, CarbonImmutable::parse('2026-10-06'))->sole();

        $this->assertSame(['OUT-1'], OccupancyGrid::unitNames($row->unit_names));
    }

    public function test_the_unit_list_does_not_say_a_unit_on_the_road_is_in_hands(): void
    {
        app(DispatchUnit::class)($this->booking, $this->road, $this->manager);

        Livewire::test(ListFleetUnits::class)->assertCanSeeTableRecords([$this->road])
            ->assertTableColumnStateSet('is_out', false, $this->road);
    }
}
