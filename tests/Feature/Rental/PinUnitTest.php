<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\InspectUnit;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Actions\UnpinUnit;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Exceptions\UnitNotPinnable;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-118 / ADR 0011: a unit is set aside for a booking before issue. A pin is an `occupancies` row with
 * an empty `actual_from`; the reading of "is it free" is the existing UnitAvailability, untouched.
 */
class PinUnitTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private Location $location;

    private int $orderId;

    private User $manager;

    private CatalogueProduct $tent;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->orderId = $this->realOrderId();
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function booking(string $from = '2026-10-05', string $to = '2026-10-07', BookingStatus $status = BookingStatus::Paid, ?CatalogueProduct $product = null): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => ($product ?? $this->tent)->id,
            'quantity' => 1, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function unit(string $no, FleetUnitStatus $status = FleetUnitStatus::Ready): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no,
            'current_location_id' => $this->location->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function pin(RentalBooking $booking, FleetUnit $unit): ?FleetUnitEvent
    {
        return app(PinUnit::class)($booking, $unit, $this->manager);
    }

    private function freeNos(string $from, string $to): array
    {
        return app(UnitAvailability::class)->freeFor($this->tent->id, CarbonImmutable::parse($from), CarbonImmutable::parse($to))->pluck('inventory_no')->all();
    }

    public function test_a_unit_is_pinned_before_issue_and_actual_from_stays_empty(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();

        $event = $this->pin($booking, $unit);

        $row = Occupancy::sole();
        $this->assertSame($unit->id, $row->fleet_unit_id);
        $this->assertSame($booking->id, $row->booking_id);
        $this->assertSame('2026-10-05', $row->planned_from->toDateString());
        $this->assertSame('2026-10-07', $row->planned_to->toDateString());
        $this->assertNull($row->actual_from);
        $this->assertNull($row->actual_to);
        $this->assertSame(FleetUnitEventType::Pinned, $event->type);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame(BookingStatus::Paid, $booking->fresh()->status, 'pinning is not issuing');
        $this->assertSame(FleetUnitStatus::Ready, $unit->fresh()->status);
        $this->assertFalse(app(UnitAvailability::class)->isOut($unit), 'a pinned unit is not out');
    }

    public function test_a_pinned_unit_is_no_longer_free_on_those_dates_by_the_existing_reading(): void
    {
        $unit = $this->unit('T-1');
        $this->unit('T-2');
        $this->assertSame(['T-1', 'T-2'], $this->freeNos('2026-10-05', '2026-10-07'));

        $this->pin($this->booking(), $unit);

        $this->assertSame(['T-2'], $this->freeNos('2026-10-05', '2026-10-07'));
        $this->assertSame(['T-2'], $this->freeNos('2026-10-07', '2026-10-09'), 'the end day is inclusive');
        $this->assertSame(['T-1', 'T-2'], $this->freeNos('2026-10-08', '2026-10-09'), 'other dates are untouched');
    }

    public function test_the_same_unit_is_not_pinned_to_two_bookings_on_overlapping_dates(): void
    {
        $unit = $this->unit('T-1');
        $this->pin($this->booking('2026-10-05', '2026-10-07'), $unit);

        try {
            $this->pin($this->booking('2026-10-07', '2026-10-09'), $unit);
            $this->fail('the overlap must be refused');
        } catch (UnitNotPinnable $e) {
            $this->assertStringContainsString('T-1', $e->getMessage());
        }
        $this->assertSame(1, Occupancy::count());

        $this->pin($this->booking('2026-10-08', '2026-10-09'), $unit);
        $this->assertSame(2, Occupancy::count(), 'a booking that does not touch is fine');
    }

    public function test_pinning_twice_to_the_same_booking_writes_nothing(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $this->pin($booking, $unit);

        $this->assertNull($this->pin($booking, $unit));
        $this->assertSame(1, Occupancy::count());
        $this->assertSame(1, FleetUnitEvent::where('type', FleetUnitEventType::Pinned->value)->count());
    }

    public function test_unpinning_frees_the_unit_again(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $this->pin($booking, $unit);
        $this->assertSame([], $this->freeNos('2026-10-05', '2026-10-07'));

        $event = app(UnpinUnit::class)($booking, $unit, $this->manager);

        $this->assertSame(0, Occupancy::count());
        $this->assertSame(['T-1'], $this->freeNos('2026-10-05', '2026-10-07'));
        $this->assertSame(FleetUnitEventType::Unpinned, $event->type);
        $this->assertSame($this->manager->id, $event->actor_id);

        $this->pin($this->booking('2026-10-06', '2026-10-06'), $unit);
        $this->assertSame(1, Occupancy::count(), 'and it can be pinned elsewhere');
    }

    public function test_an_issued_unit_is_not_unpinned(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        app(IssueUnit::class)($booking, $unit, $this->manager);
        $before = Occupancy::sole()->getAttributes();

        try {
            app(UnpinUnit::class)($booking, $unit, $this->manager);
            $this->fail('an issued unit goes back by a return');
        } catch (UnitNotPinnable $e) {
            $this->assertStringContainsString('already issued', $e->getMessage());
        }

        $this->assertSame($before, Occupancy::sole()->getAttributes());
        $this->assertSame(0, FleetUnitEvent::where('type', FleetUnitEventType::Unpinned->value)->count());
    }

    public function test_unpinning_what_was_never_pinned_is_refused(): void
    {
        $this->expectException(UnitNotPinnable::class);
        app(UnpinUnit::class)($this->booking(), $this->unit('T-1'), $this->manager);
    }

    public function test_issue_over_a_pinned_unit_uses_the_same_row(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $this->pin($booking, $unit);
        $pinnedId = Occupancy::sole()->id;

        app(IssueUnit::class)($booking, $unit, $this->manager);

        $row = Occupancy::sole();
        $this->assertSame($pinnedId, $row->id, 'one booking, one unit, one row');
        $this->assertNotNull($row->actual_from);
        $this->assertNull($row->actual_to);
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
        $this->assertTrue(app(UnitAvailability::class)->isOut($unit));
    }

    public function test_the_whole_flow_through_a_pin_ends_as_without_one(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $this->pin($booking, $unit);
        app(IssueUnit::class)($booking, $unit, $this->manager);
        app(ReceiveBooking::class)($booking, $this->manager);
        app(InspectUnit::class)($unit, FleetUnitStatus::Ready, $this->manager);

        $row = Occupancy::sole();
        $this->assertNotNull($row->actual_from);
        $this->assertNotNull($row->actual_to);
        $this->assertSame(['T-1'], $this->freeNos('2026-10-05', '2026-10-07'));
    }

    public function test_receiving_a_booking_does_not_return_a_unit_that_was_only_pinned(): void
    {
        $issued = $this->unit('T-1');
        $pinned = $this->unit('T-2');
        $booking = $this->booking();
        $booking->update(['quantity' => 2]);
        app(IssueUnit::class)($booking, $issued, $this->manager);
        $this->pin($booking, $pinned);

        $events = app(ReceiveBooking::class)($booking, $this->manager);

        $this->assertCount(1, $events);
        $this->assertSame($issued->id, $events[0]->fleet_unit_id);
    }

    public function test_a_booking_without_a_pin_and_an_issue_without_a_pin_work_as_before(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $this->assertSame(0, Occupancy::count(), 'a booking with no pin is a normal state and holds nothing');
        $this->assertSame(['T-1'], $this->freeNos('2026-10-05', '2026-10-07'));

        $event = app(IssueUnit::class)($booking, $unit, $this->manager);

        $this->assertSame(FleetUnitEventType::Issued, $event->type);
        $row = Occupancy::sole();
        $this->assertNotNull($row->actual_from);
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
    }

    public function test_a_model_without_per_unit_tracking_cannot_be_pinned(): void
    {
        $counted = CatalogueProduct::create(['slug' => 'counted', 'servicing_days' => 1, 'tracks_units' => false, 'fleet_capacity' => 3]);
        $booking = $this->booking('2026-10-05', '2026-10-07', BookingStatus::Paid, $counted);
        $unit = $this->unit('T-1');

        try {
            $this->pin($booking, $unit);
            $this->fail('a unit of another model');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, Occupancy::count());
        }

        // The unit of a counted model cannot exist (the model refuses it), so the guard is forced here:
        // the row is turned counted under the model's own guard while its unit stays, and the pin still refuses.
        DB::table('catalogue_products')->where('id', $this->tent->id)->update(['tracks_units' => false, 'fleet_capacity' => 3]);
        try {
            $this->pin($this->booking(), $unit);
            $this->fail('a counted model has no units to pin');
        } catch (UnitNotPinnable $e) {
            $this->assertStringContainsString('not tracked', $e->getMessage());
        }
        $this->assertSame(0, Occupancy::count());
    }

    public function test_cancelled_and_returned_bookings_and_not_ready_units_are_refused(): void
    {
        $unit = $this->unit('T-1');
        $broken = $this->unit('T-2', FleetUnitStatus::Repair);
        foreach ([BookingStatus::Cancelled, BookingStatus::Returned] as $status) {
            try {
                $this->pin($this->booking('2026-10-05', '2026-10-07', $status), $unit);
                $this->fail("{$status->value} takes no unit");
            } catch (UnitNotPinnable) {
            }
        }
        try {
            $this->pin($this->booking(), $broken);
            $this->fail('a unit in repair is not free');
        } catch (UnitNotPinnable) {
        }
        $this->assertSame(0, Occupancy::count());
    }

    public function test_the_board_shows_a_pinned_unit_differently_from_an_issued_one(): void
    {
        $pinnedUnit = $this->unit('T-1');
        $issuedUnit = $this->unit('T-2');
        $this->pin($this->booking('2026-10-05', '2026-10-07'), $pinnedUnit);
        app(IssueUnit::class)($this->booking('2026-10-05', '2026-10-07'), $issuedUnit, $this->manager);

        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'));
        $columns = collect($grid['groups'])->flatMap(fn ($g) => $g['models'])->first()['columns'];
        $this->assertTrue($columns[0]['cells']['2026-10-06']['pinned']);
        $this->assertFalse($columns[1]['cells']['2026-10-06']['pinned']);
        $this->assertStringContainsString('Закріплено', $columns[0]['cells']['2026-10-05']['title']);

        $html = Livewire::test(OccupancyBoard::class)->set('month', '2026-10')->html();
        $this->assertSame(3, substr_count($html, 'data-pinned="1"'), 'three days of the pin');
        $this->assertSame(1, substr_count($html, 'data-occ="pin"'), 'П stands on the first day of the pin');
        $this->assertSame(1, substr_count($html, 'data-occ="start"'), 'З only on the issued one');
        $this->assertSame(3, substr_count($html, 'occ-pinned'), 'the dashed class sits on the pinned cells only');
    }

    public function test_the_board_stays_at_nine_queries_with_pins(): void
    {
        $unit = $this->unit('T-1');
        $this->pin($this->booking(), $unit);
        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });

        app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'));

        $this->assertSame(9, $n);
    }
}
