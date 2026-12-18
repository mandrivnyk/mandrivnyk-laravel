<?php

namespace Tests\Feature\Rental;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Rental\Actions\ConfirmArrival;
use App\Modules\Rental\Actions\DispatchUnit;
use App\Modules\Rental\Actions\InspectUnit;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Actions\ReinstateUnit;
use App\Modules\Rental\Actions\SendBackUnit;
use App\Modules\Rental\Actions\TransitionUnit;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\TransitRefused;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Fleet\PinReasons;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-195 / ADR 0012: a thing on the post's road, and a unit in servicing, are occupancy like a rental is.
 *
 * Every test that says "held" asks {@see UnitAvailability::freeFor()} about a period that has NOTHING to do with the
 * dates the row was written with, because a road has no dates: its end is an event.
 */
class TransitOccupancyTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private Location $location;

    private User $manager;

    private CatalogueProduct $tent;

    private FleetUnit $unit;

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
        $this->unit = $this->makeUnit('T-1');
        $this->booking = $this->makeBooking(BookingStatus::Paid);
    }

    private function makeUnit(string $no, FleetUnitStatus $status = FleetUnitStatus::Ready): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no,
            'current_location_id' => $this->location->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function makeBooking(BookingStatus $status, string $from = '2026-10-06', string $to = '2026-10-08'): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $this->tent->id,
            'quantity' => 1, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function free(string $from, string $to): array
    {
        return app(UnitAvailability::class)->freeFor($this->tent->id, CarbonImmutable::parse($from), CarbonImmutable::parse($to))->pluck('inventory_no')->all();
    }

    private function rows(OccupancyCause $cause)
    {
        return DB::table('occupancies')->where('cause', $cause->value)->get();
    }

    // ---- transit out ----------------------------------------------------------------------

    public function test_dispatch_opens_a_transit_out_row_and_the_unit_stops_being_offered_for_any_period(): void
    {
        $this->assertSame(['T-1'], $this->free('2026-10-06', '2026-10-08'));

        $event = app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);

        $row = $this->rows(OccupancyCause::TransitOut)->sole();
        $this->assertSame($this->unit->id, $row->fleet_unit_id);
        $this->assertSame($this->booking->id, $row->booking_id);
        $this->assertNotNull($row->actual_from);
        $this->assertNull($row->actual_to);
        $this->assertSame(FleetUnitEventType::Dispatched, $event->type);
        $this->assertSame($this->manager->id, $event->actor_id);

        // The row's own dates are the day of dispatch; the unit is held for a period years away all the same.
        $this->assertSame([], $this->free('2026-10-06', '2026-10-08'));
        $this->assertSame([], $this->free('2026-10-05', '2026-10-05'));
        $this->assertSame([], $this->free('2027-03-01', '2027-03-02'));
    }

    public function test_dispatch_touches_neither_the_booking_nor_the_status_of_the_unit(): void
    {
        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);

        $this->assertSame(BookingStatus::Paid, $this->booking->fresh()->status);
        $this->assertSame(FleetUnitStatus::Ready, $this->unit->fresh()->status);
        $this->assertSame(0, DB::table('rental_booking_events')->count());
        $this->assertSame(0, $this->rows(OccupancyCause::Booking)->count());
    }

    public function test_a_road_has_no_term_time_does_not_end_it(): void
    {
        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);

        $this->travelTo('2026-12-31 10:00:00');
        $this->assertNull($this->rows(OccupancyCause::TransitOut)->sole()->actual_to);
        $this->assertSame([], $this->free('2027-01-10', '2027-01-12'));
    }

    public function test_dispatch_refuses_a_cancelled_or_returned_booking_and_a_unit_already_on_the_road(): void
    {
        foreach ([BookingStatus::Cancelled, BookingStatus::Returned] as $status) {
            $closed = $this->makeBooking($status);
            try {
                app(DispatchUnit::class)($closed, $this->unit, $this->manager);
                $this->fail("A {$status->value} booking sent a thing.");
            } catch (TransitRefused) {
            }
        }
        $this->assertSame(0, DB::table('occupancies')->count());

        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);
        $this->expectException(TransitRefused::class);
        app(DispatchUnit::class)($this->makeBooking(BookingStatus::Paid), $this->unit, $this->manager);
    }

    public function test_a_second_road_leaves_exactly_one_open_row(): void
    {
        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);
        try {
            app(SendBackUnit::class)($this->booking, $this->unit, $this->manager);
            $this->fail('The unit was sent back before its arrival was confirmed.');
        } catch (TransitRefused) {
        }

        $this->assertSame(1, DB::table('occupancies')->count());
    }

    public function test_a_unit_of_another_model_is_not_dispatched_under_this_booking(): void
    {
        $other = CatalogueProduct::create(['slug' => 'tent-b', 'servicing_days' => 1, 'tracks_units' => true]);
        $foreign = FleetUnit::create([
            'catalogue_product_id' => $other->id, 'inventory_no' => 'B-1',
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);

        $this->expectException(InvalidArgumentException::class);
        app(DispatchUnit::class)($this->booking, $foreign, $this->manager);
    }

    public function test_confirming_the_arrival_closes_the_road_and_frees_the_unit(): void
    {
        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);
        $this->travelTo('2026-10-07 09:00:00');

        $event = app(ConfirmArrival::class)($this->unit, $this->manager);

        $this->assertSame(FleetUnitEventType::Arrived, $event->type);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame('2026-10-07 09:00:00', $this->rows(OccupancyCause::TransitOut)->sole()->actual_to);
        $this->assertSame(['T-1'], $this->free('2027-03-01', '2027-03-02'));
        $this->assertNull(app(ConfirmArrival::class)($this->unit, $this->manager), 'a unit on no road writes nothing');
        $this->assertSame(1, DB::table('fleet_unit_events')->where('type', 'arrived')->count());
    }

    // ---- transit back ---------------------------------------------------------------------

    public function test_sending_back_opens_transit_back_and_inspection_does_not_free_a_unit_still_on_the_road(): void
    {
        $issued = $this->makeBooking(BookingStatus::Paid);
        app(IssueUnit::class)($issued, $this->unit, $this->manager);

        $event = app(SendBackUnit::class)($issued, $this->unit, $this->manager);
        $this->assertSame(FleetUnitEventType::SentBack, $event->type);
        $back = $this->rows(OccupancyCause::TransitBack)->sole();
        $this->assertNull($back->actual_to);

        // The shop receives and inspects while the arrival is still not confirmed: the booking row closes, the road does not.
        app(ReceiveBooking::class)($issued, $this->manager);
        app(InspectUnit::class)($this->unit, FleetUnitStatus::Ready, $this->manager);
        $this->assertNotNull($this->rows(OccupancyCause::Booking)->sole()->actual_to);
        $this->assertNull($this->rows(OccupancyCause::TransitBack)->sole()->actual_to);
        $this->assertSame([], $this->free('2027-03-01', '2027-03-02'));

        app(ConfirmArrival::class)($this->unit, $this->manager);
        $this->assertSame(['T-1'], $this->free('2027-03-01', '2027-03-02'));
    }

    public function test_the_whole_road_there_and_back_ends_only_by_two_confirmations(): void
    {
        $b = $this->makeBooking(BookingStatus::Paid);
        app(DispatchUnit::class)($b, $this->unit, $this->manager);
        app(IssueUnit::class)($b, $this->unit, $this->manager);
        app(ConfirmArrival::class)($this->unit, $this->manager);
        app(SendBackUnit::class)($b, $this->unit, $this->manager);
        $this->assertSame([], $this->free('2027-03-01', '2027-03-02'));
        app(ConfirmArrival::class)($this->unit, $this->manager);
        app(ReceiveBooking::class)($b, $this->manager);
        $this->assertSame([], $this->free('2026-10-06', '2026-10-08'), 'returned, not inspected: still held (ADR 0011)');
        app(InspectUnit::class)($this->unit, FleetUnitStatus::Ready, $this->manager);

        $this->assertSame(['T-1'], $this->free('2027-03-01', '2027-03-02'));
        $this->assertSame(0, DB::table('occupancies')->whereNull('actual_to')->count());
    }

    public function test_a_road_does_not_count_as_issued_and_does_not_block_issuing(): void
    {
        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);

        $this->assertFalse(app(UnitAvailability::class)->isOut($this->unit));
        app(IssueUnit::class)($this->booking, $this->unit, $this->manager);
        $this->assertSame(BookingStatus::Issued, $this->booking->fresh()->status);
    }

    public function test_the_pin_screen_names_a_road_as_the_holder_not_a_service(): void
    {
        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);
        $other = $this->makeBooking(BookingStatus::Paid, '2026-11-01', '2026-11-03');

        $refused = app(PinReasons::class)->forBooking($other)['refused'];

        $this->assertStringContainsString('у дорозі до клієнта', $refused[$this->unit->id]);
        $this->assertStringNotContainsString('обслуговування', $refused[$this->unit->id]);
    }

    // ---- servicing ------------------------------------------------------------------------

    public function test_entering_a_servicing_state_opens_one_servicing_row_and_leaving_it_closes_it(): void
    {
        $transition = app(TransitionUnit::class);

        $transition($this->unit, FleetUnitStatus::Cleaning, $this->manager);
        $row = $this->rows(OccupancyCause::Servicing)->sole();
        $this->assertNull($row->booking_id);
        $this->assertSame($this->unit->id, $row->fleet_unit_id);
        $this->assertNull($row->actual_to);

        $transition($this->unit, FleetUnitStatus::Repair, $this->manager);
        $this->assertSame(1, $this->rows(OccupancyCause::Servicing)->count(), 'cleaning into repair is the same servicing');

        $this->travelTo('2026-10-09 12:00:00');
        $transition($this->unit, FleetUnitStatus::Ready, $this->manager);
        $this->assertSame('2026-10-09 12:00:00', $this->rows(OccupancyCause::Servicing)->sole()->actual_to);
    }

    public function test_inspection_into_a_servicing_state_and_back_to_ready_goes_the_same_way(): void
    {
        app(InspectUnit::class)($this->unit, FleetUnitStatus::Recompleting, $this->manager);
        $this->assertNull($this->rows(OccupancyCause::Servicing)->sole()->actual_to);

        app(InspectUnit::class)($this->unit, FleetUnitStatus::Ready, $this->manager);
        $this->assertNotNull($this->rows(OccupancyCause::Servicing)->sole()->actual_to);
        $this->assertSame(['T-1'], $this->free('2026-10-06', '2026-10-08'));
    }

    public function test_writing_off_ends_the_servicing_and_reinstating_into_repair_begins_a_new_one(): void
    {
        app(TransitionUnit::class)($this->unit, FleetUnitStatus::Repair, $this->manager);
        app(TransitionUnit::class)($this->unit, FleetUnitStatus::WrittenOff, $this->manager);
        $this->assertNotNull($this->rows(OccupancyCause::Servicing)->sole()->actual_to);

        app(ReinstateUnit::class)($this->unit, $this->manager, 'found it again');
        $rows = $this->rows(OccupancyCause::Servicing);
        $this->assertSame(FleetUnitStatus::Recompleting, $this->unit->fresh()->status, ReinstateUnit::RETURNS_TO->value);
        $this->assertSame(2, $rows->count());
        $this->assertSame(1, $rows->whereNull('actual_to')->count());
    }

    public function test_a_servicing_row_holds_the_unit_whatever_the_dates_say(): void
    {
        DB::table('fleet_units')->where('id', $this->unit->id)->update(['status' => 'ready']);
        app(TransitionUnit::class)($this->unit, FleetUnitStatus::Cleaning, $this->manager);
        DB::table('fleet_units')->where('id', $this->unit->id)->update(['status' => 'ready']);

        $this->assertSame([], $this->free('2030-01-01', '2030-01-02'), 'the row alone holds it: the status was put back by hand');
    }

    // ---- the board ------------------------------------------------------------------------

    private function model(string $month = '2026-10'): array
    {
        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse($month.'-01'));

        return collect($grid['groups'])->flatMap(fn ($g) => $g['models'])->firstWhere('product_id', $this->tent->id);
    }

    private function cells(string $month = '2026-10'): array
    {
        return $this->model($month)['columns'][0]['cells'];
    }

    public function test_the_board_paints_an_unconfirmed_road_from_the_day_it_left_to_the_end_of_the_month(): void
    {
        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);
        $cells = $this->cells();

        $this->assertArrayNotHasKey('2026-10-04', $cells);
        $this->assertSame('transit', $cells['2026-10-05']['kind']);
        $this->assertSame('transit_out', $cells['2026-10-05']['transit']);
        $this->assertTrue($cells['2026-10-05']['open']);
        $this->assertSame('transit', $cells['2026-10-31']['kind']);
        $this->assertSame('transit', $this->cells('2026-11')['2026-11-30']['kind'], 'the next month too: no date ends it');
        $this->assertTrue($this->model()['busy']);
    }

    public function test_the_board_stops_painting_the_road_on_the_day_the_arrival_was_confirmed(): void
    {
        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);
        $this->travelTo('2026-10-07 09:00:00');
        app(ConfirmArrival::class)($this->unit, $this->manager);
        $cells = $this->cells();

        $this->assertSame('transit', $cells['2026-10-07']['kind']);
        $this->assertFalse($cells['2026-10-07']['open']);
        $this->assertArrayNotHasKey('2026-10-08', $cells);
        $this->assertSame([], $this->cells('2026-11'));
    }

    public function test_a_booking_strip_keeps_its_cell_and_the_road_is_said_in_its_tooltip(): void
    {
        app(IssueUnit::class)($this->booking, $this->unit, $this->manager);
        app(ConfirmArrival::class)($this->unit, $this->manager);
        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);
        $cells = $this->cells();

        $this->assertSame('booking', $cells['2026-10-06']['kind']);
        $this->assertStringContainsString('у дорозі до клієнта', $cells['2026-10-06']['title']);
        $this->assertSame('transit', $cells['2026-10-05']['kind']);
    }

    public function test_back_roads_are_painted_with_their_own_word(): void
    {
        $b = $this->makeBooking(BookingStatus::Paid);
        app(IssueUnit::class)($b, $this->unit, $this->manager);
        app(SendBackUnit::class)($b, $this->unit, $this->manager);

        $this->assertSame('НАЗАД', $this->cells()['2026-10-31']['word']);
        $this->assertSame('transit_back', $this->cells()['2026-10-31']['transit']);
    }

    public function test_a_servicing_unit_is_drawn_once_by_its_state_not_twice(): void
    {
        app(TransitionUnit::class)($this->unit, FleetUnitStatus::Repair, $this->manager);

        $cell = $this->cells()['2026-10-05'];
        $this->assertSame('state', $cell['kind']);
        $this->assertSame('repair', $cell['state']);
    }

    public function test_the_board_costs_the_same_number_of_queries_with_roads_on_it(): void
    {
        $count = function (): int {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'));

            return $n;
        };
        $without = $count();

        $other = $this->makeUnit('T-2');
        $b = $this->makeBooking(BookingStatus::Paid);
        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);
        app(DispatchUnit::class)($b, $other, $this->manager);

        $this->assertSame($without, $count());
        $this->assertSame(9, $count());
    }

    // ---- the screen -----------------------------------------------------------------------

    public function test_the_buttons_dispatch_and_confirm_through_the_real_list_and_the_html_carries_them(): void
    {
        $issued = $this->makeBooking(BookingStatus::Issued);
        $page = fn () => Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued');

        $page()->callAction(TestAction::make('dispatch')->table($issued), ['unit_id' => $this->unit->id]);
        $this->assertNull($this->rows(OccupancyCause::TransitOut)->sole()->actual_to);

        $html = $this->get(BookingIssuanceResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringContainsString('Річ прибула', $html, 'a unit on the road gets the confirm button');
        $this->assertStringContainsString('Відправити поштою', $html);

        $page()->callAction(TestAction::make('confirmArrival')->table($issued), ['unit_id' => $this->unit->id]);
        $this->assertNotNull($this->rows(OccupancyCause::TransitOut)->sole()->actual_to);

        $html = $this->get(BookingIssuanceResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Річ прибула', $html, 'no road, no confirm button');
    }

    public function test_the_send_back_button_is_there_only_for_a_booking_with_an_issued_unit(): void
    {
        $issued = $this->makeBooking(BookingStatus::Issued);

        $html = $this->get(BookingIssuanceResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Клієнт відправив назад', $html, 'nothing issued under the booking yet');

        $this->unit->update(['status' => FleetUnitStatus::Ready]);
        app(IssueUnit::class)($issued, $this->unit, $this->manager);
        $html = $this->get(BookingIssuanceResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringContainsString('Клієнт відправив назад', $html);

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued')
            ->callAction(TestAction::make('sendBack')->table($issued), ['unit_id' => $this->unit->id]);
        $this->assertNull($this->rows(OccupancyCause::TransitBack)->sole()->actual_to);
    }

    public function test_the_issue_screen_does_not_mistake_a_road_for_an_issued_unit_or_a_pin(): void
    {
        $paid = $this->makeBooking(BookingStatus::Paid);
        app(DispatchUnit::class)($paid, $this->unit, $this->manager);

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid')
            ->assertSee('ще не видано')
            ->assertSee('нічого не закріплено');
    }

    public function test_only_the_full_access_role_may_work_the_post_buttons(): void
    {
        $catalogueOnly = User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]);

        foreach (['dispatchUnit', 'sendBack', 'confirmArrival'] as $ability) {
            $this->assertTrue($this->manager->can($ability, $this->booking), $ability);
            $this->assertFalse($catalogueOnly->can($ability, $this->booking), $ability);
        }
    }
}
