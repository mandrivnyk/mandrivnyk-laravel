<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\CancelBooking;
use App\Modules\Rental\Actions\DispatchUnit;
use App\Modules\Rental\Actions\ExtendBooking;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Actions\ReplaceBookedGear;
use App\Modules\Rental\Actions\UnpinUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\UnitNotPinnable;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-203: the other eight readers of `occupancies` that assume the row is a `booking` one (P-198 pinned the first
 * nine). Each test below stands for ONE of them and is red when only that one `cause = booking` filter is taken off.
 * The filters themselves are right; these are the guards they lacked.
 *
 * Which road each test uses. Every one of the eight also requires `actual_to IS NULL`, so a road already CONFIRMED
 * (closed) never reaches them: all eight catch the OPEN road (an open `transit_out` row of the booking, written by
 * {@see DispatchUnit}, `actual_from` set). The one exception is {@see self::test_issue_unit_does_not_take_a_road_row_for_the_pin}:
 * it needs `actual_from = null`, which no action writes for a road, so that row is built by hand (the same
 * situation as `pinnedUnits()` in {@see OccupancyCauseFilterTest}); it guards a state nothing writes today.
 */
class OccupancyCauseFilterActionsTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private Location $location;

    private User $manager;

    private CatalogueProduct $tent;

    private CatalogueProduct $big;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2030-02-06 10:00:00');
        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = $this->product('tent-a');
        $this->big = $this->product('tent-big');
    }

    private function product(string $slug): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);
        $t = RentalTariff::create(['catalogue_product_id' => $p->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250, 4 => 1500, 5 => 1700] as $day => $price) {
            $t->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $p;
    }

    private function unit(string $no): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no, 'size' => null,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function booking(BookingStatus $status = BookingStatus::Paid, string $from = '2030-02-10', string $to = '2030-02-13'): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $this->tent->id,
            'quantity' => 1, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 3, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 3,
            'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    /** The open road of the booking on the unit, written by the real action. */
    private function dispatch(RentalBooking $booking, FleetUnit $unit): Occupancy
    {
        app(DispatchUnit::class)($booking, $unit, $this->manager);

        return Occupancy::where('fleet_unit_id', $unit->id)->where('cause', OccupancyCause::TransitOut->value)->sole();
    }

    /** OPEN road. ReceiveBooking:46 */
    public function test_receive_booking_writes_no_return_for_a_unit_on_the_road(): void
    {
        $booking = $this->booking();
        $issued = $this->unit('OUT-1');
        $road = $this->unit('ROAD-1');
        app(IssueUnit::class)($booking, $issued, $this->manager);
        $this->dispatch($booking, $road);

        $events = app(ReceiveBooking::class)($booking, $this->manager);

        $this->assertSame([$issued->id], array_map(fn ($e) => $e->fleet_unit_id, $events), 'the return is written for the issued unit only');
        $this->assertSame(0, $road->events()->where('type', 'returned')->count());
    }

    /** OPEN road. PinUnit:61 */
    public function test_pin_unit_says_not_free_for_a_unit_on_the_road_of_the_same_booking(): void
    {
        $booking = $this->booking();
        $road = $this->unit('ROAD-1');
        $this->dispatch($booking, $road);

        try {
            app(PinUnit::class)($booking, $road, $this->manager);
            $this->fail('A unit on the road must not be pinned, nor silently reported as already pinned.');
        } catch (UnitNotPinnable $e) {
            $this->assertStringContainsString('is not ready or is held', $e->getMessage());
        }
        $this->assertSame(0, Occupancy::where('cause', OccupancyCause::Booking->value)->count());
    }

    /** OPEN road. CancelBooking:78 */
    public function test_cancel_booking_with_an_open_road_is_cancelled_not_refused_as_issued(): void
    {
        $booking = $this->booking();
        $road = $this->unit('ROAD-1');
        $row = $this->dispatch($booking, $road);

        app(CancelBooking::class)($booking, $this->manager, CancellationKind::Client, 'Клієнт відмовився');

        $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->status);
        $this->assertNotNull(Occupancy::find($row->id), 'the road is not the cancellation business and is not deleted with the pins');
    }

    /** OPEN road. ReplaceBookedGear:85 */
    public function test_replace_booked_gear_is_not_blocked_by_a_road(): void
    {
        $booking = $this->booking();
        $road = $this->unit('ROAD-1');
        $row = $this->dispatch($booking, $road);

        app(ReplaceBookedGear::class)($booking, $this->big, $this->manager, 'Намет на 4 особи');

        $this->assertSame($this->big->id, $booking->fresh()->catalogue_product_id);
        $this->assertNotNull(Occupancy::find($row->id), 'the road is not deleted with the pins');
    }

    /** Hand-built row (see the class docblock). IssueUnit:70 */
    public function test_issue_unit_does_not_take_a_road_row_for_the_pin(): void
    {
        $booking = $this->booking();
        $unit = $this->unit('U-1');
        $road = Occupancy::create([
            'catalogue_product_id' => $this->tent->id, 'fleet_unit_id' => $unit->id, 'location_id' => $this->location->id,
            'cause' => OccupancyCause::TransitOut, 'booking_id' => $booking->id,
            'planned_from' => '2030-02-06', 'planned_to' => '2030-02-06', 'actual_from' => null,
        ]);

        app(IssueUnit::class)($booking, $unit, $this->manager);

        $this->assertSame(OccupancyCause::TransitOut, $road->fresh()->cause, 'the road row is not turned into the issue');
        $this->assertNull($road->fresh()->actual_from);
        $this->assertSame(1, Occupancy::where('cause', OccupancyCause::Booking->value)->whereNotNull('actual_from')->count());
    }

    /** OPEN road. UnpinUnit:35 */
    public function test_unpin_unit_says_not_pinned_for_a_unit_on_the_road(): void
    {
        $booking = $this->booking();
        $road = $this->unit('ROAD-1');
        $row = $this->dispatch($booking, $road);

        try {
            app(UnpinUnit::class)($booking, $road, $this->manager);
            $this->fail('Nothing is pinned, so unpinning is refused.');
        } catch (UnitNotPinnable $e) {
            $this->assertStringContainsString('is not pinned', $e->getMessage());
        }
        $this->assertNotNull(Occupancy::find($row->id));
    }

    private function issuedBooking(string $unitNo = 'T-1'): array
    {
        $booking = $this->booking(BookingStatus::Paid, '2030-02-05', '2030-02-08');
        $unit = $this->unit($unitNo);
        app(IssueUnit::class)($booking, $unit, $this->manager);

        return [$booking->fresh(), $unit];
    }

    /** OPEN road. ExtendBooking:128 */
    public function test_extend_booking_does_not_move_the_end_of_a_road(): void
    {
        [$booking] = $this->issuedBooking();
        $road = $this->dispatch($booking, $this->unit('ROAD-1'));
        $this->assertSame('2030-02-06', $road->planned_to->toDateString());

        app(ExtendBooking::class)($booking, '2030-02-12', $this->manager, 'Клієнт подзвонив');

        $this->assertSame('2030-02-06', $road->fresh()->planned_to->toDateString(), 'a road has no end date to extend');
        $this->assertSame(['2030-02-12'], Occupancy::where('cause', OccupancyCause::Booking->value)->get()->map(fn ($o) => $o->planned_to->toDateString())->all());
    }

    /** OPEN road of ANOTHER booking on a unit this one holds. ExtendBooking:154 */
    public function test_extend_booking_does_not_report_a_road_of_another_booking_as_a_unit_conflict(): void
    {
        [$booking, $unit] = $this->issuedBooking();
        $other = $this->booking(BookingStatus::Paid, '2030-03-01', '2030-03-03');
        $this->travelTo('2030-02-09 10:00:00');
        $this->dispatch($other, $unit); // the road is dated 2030-02-09, inside the added days 02-09..02-12

        $result = app(ExtendBooking::class)($booking, '2030-02-12', $this->manager, 'Клієнт подзвонив');

        $this->assertCount(0, $result->unitConflicts, 'a road is not a booking clash');
    }
}
