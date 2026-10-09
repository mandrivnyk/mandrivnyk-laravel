<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Actions\InspectUnit;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-162: one order walked from the request to "returned", through the real
 * actions, up to where the system stops today. Nothing is added to make it go
 * further; a missing step stays missing.
 *
 * HOW TO READ THIS FILE. Two kinds of test, told apart by name:
 *
 *  - `test_chain_*`   states CORRECT behaviour of the links that exist. If one
 *                     of these goes red, a link broke.
 *  - `test_BOUNDARY_*` states a GAP, not a design. Each asserts that two links
 *                     are NOT connected today. They are expected to go red the
 *                     day someone connects them (P-168 deposit, P-169
 *                     cancellation, P-176 prolongation, or a sync between the
 *                     order ladder and the booking ladder). That is the point:
 *                     the failing test names the gap that just closed. Then
 *                     flip the assertion into a `test_chain_*` one; do not
 *                     "fix" it back to keep the gap.
 */
class OrderChainWalkTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Order $order;

    private RentalBooking $booking;

    private FleetUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-10-05');
        $location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();

        $product = CatalogueProduct::create(['slug' => 'walk-tent', 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => 'Намет walk']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 2, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
        $this->unit = FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => 'W-1', 'size' => null,
            'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);

        $created = app(CreateOrder::class)($this->manager, null, ['name' => 'Walk', 'phone' => '+38 (067) 555-00-11'], [
            ['product_id' => $product->id, 'date_from' => '2026-10-06', 'date_to' => '2026-10-07', 'quantity' => 1],
        ]);
        $this->order = $created->order;
        $this->booking = RentalBooking::query()->where('order_id', $this->order->id)->firstOrFail();
    }

    private function rows(string $table): int
    {
        return DB::table($table)->count();
    }

    private function orderTo(OrderStatus $to): void
    {
        (new TransitionOrder)($this->order, $to, $this->manager);
    }

    /** Walks every step that has an action; stops after "inspected" and the order's own transition to returned. */
    private function walkToTheEnd(): void
    {
        $this->orderTo(OrderStatus::Verbal);
        $this->orderTo(OrderStatus::Paid);
        app(IssueUnit::class)($this->booking, $this->unit, $this->manager);
        $this->orderTo(OrderStatus::Issued);
        app(ReceiveBooking::class)($this->booking, $this->manager);
        app(InspectUnit::class)($this->unit, FleetUnitStatus::Ready, $this->manager);
        $this->orderTo(OrderStatus::Returned);
    }

    // ---- correct behaviour of the links that exist ----------------------------------------

    public function test_chain_creation_writes_an_order_a_request_booking_and_one_order_event_with_the_actor(): void
    {
        $this->assertSame(OrderStatus::Processing, $this->order->fresh()->status);
        $this->assertSame(BookingStatus::Request, $this->booking->fresh()->status);
        $this->assertSame(1, $this->rows('order_events'));
        $this->assertSame($this->manager->id, DB::table('order_events')->value('actor_id'));
    }

    public function test_chain_issue_holds_the_unit_with_an_open_occupancy_and_records_the_actor(): void
    {
        $this->orderTo(OrderStatus::Paid);
        app(IssueUnit::class)($this->booking, $this->unit, $this->manager);

        $this->assertSame(BookingStatus::Issued, $this->booking->fresh()->status);
        $occupancy = DB::table('occupancies')->sole();
        $this->assertSame($this->unit->id, $occupancy->fleet_unit_id);
        $this->assertNotNull($occupancy->actual_from);
        $this->assertNull($occupancy->actual_to);

        $bookingEvent = DB::table('rental_booking_events')->sole();
        $this->assertSame($this->manager->id, $bookingEvent->actor_id);
        $this->assertSame('request', $bookingEvent->from_status);
        $this->assertSame('issued', $bookingEvent->to_status);
        $this->assertSame($this->manager->id, DB::table('fleet_unit_events')->where('type', 'issued')->value('actor_id'));
    }

    public function test_chain_return_keeps_the_unit_held_and_inspection_releases_it(): void
    {
        $this->orderTo(OrderStatus::Paid);
        app(IssueUnit::class)($this->booking, $this->unit, $this->manager);
        app(ReceiveBooking::class)($this->booking, $this->manager);

        $this->assertSame(BookingStatus::Returned, $this->booking->fresh()->status);
        $this->assertNull(DB::table('occupancies')->sole()->actual_to, 'returned, not yet inspected: still held (ADR 0011)');

        app(InspectUnit::class)($this->unit, FleetUnitStatus::Ready, $this->manager);

        $this->assertNotNull(DB::table('occupancies')->sole()->actual_to);
    }

    public function test_chain_every_event_the_walk_wrote_names_a_stored_person(): void
    {
        $this->walkToTheEnd();

        foreach (['order_events', 'rental_booking_events', 'fleet_unit_events'] as $table) {
            $this->assertGreaterThan(0, $this->rows($table), $table);
            $this->assertSame(0, DB::table($table)->whereNull('actor_id')->count(), "$table: an event without an actor");
        }
        $this->assertSame([$this->manager->id], DB::table('rental_booking_events')->pluck('actor_id')->unique()->values()->all());
    }

    public function test_chain_the_walk_ends_with_the_numbers_the_card_asks_for(): void
    {
        $this->walkToTheEnd();

        $this->assertSame(1, $this->rows('occupancies'));
        $this->assertSame(2, $this->rows('rental_booking_events'), 'issued, returned');
        $this->assertSame(5, $this->rows('order_events'), 'create + four transitions');
        $this->assertSame(3, $this->rows('fleet_unit_events'), 'issued, returned, inspected');
        $this->assertSame(OrderStatus::Returned, $this->order->fresh()->status);
        $this->assertSame(BookingStatus::Returned, $this->booking->fresh()->status);
    }

    // ---- BOUNDARY: today's gaps, NOT design. Expected to go red when a gap is closed ------

    public function test_BOUNDARY_no_deposit_row_is_ever_created_P168(): void
    {
        $this->walkToTheEnd();

        $this->assertSame(0, $this->rows('deposits'), 'nothing creates a Deposit (app/ has no Deposit::create); P-168');
    }

    public function test_BOUNDARY_order_status_does_not_move_the_booking(): void
    {
        $this->orderTo(OrderStatus::Verbal);
        $this->orderTo(OrderStatus::Paid);

        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status);
        $this->assertSame(BookingStatus::Request, $this->booking->fresh()->status, 'TransitionOrder writes orders.status only');
        $this->assertSame(0, $this->rows('rental_booking_events'));
    }

    public function test_BOUNDARY_issue_and_return_do_not_move_the_order(): void
    {
        $this->orderTo(OrderStatus::Paid);
        app(IssueUnit::class)($this->booking, $this->unit, $this->manager);
        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status, 'IssueUnit changes the booking only');

        app(ReceiveBooking::class)($this->booking, $this->manager);
        app(InspectUnit::class)($this->unit, FleetUnitStatus::Ready, $this->manager);
        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status, 'after issue and return the order is still paid');
    }

    public function test_BOUNDARY_creating_the_order_gives_its_booking_no_event(): void
    {
        $this->assertSame(0, DB::table('rental_booking_events')->where('booking_id', $this->booking->id)->count());
        $this->assertSame(0, $this->rows('occupancies'));
    }

    public function test_BOUNDARY_nothing_cancels_a_booking_P169(): void
    {
        $this->walkToTheEnd();

        $this->assertSame(0, DB::table('rental_booking_events')->where('to_status', BookingStatus::Cancelled->value)->count());
        $this->assertSame(0, DB::table('rental_bookings')->where('status', BookingStatus::Cancelled->value)->count());
    }

    public function test_BOUNDARY_only_the_booking_cause_of_occupancy_is_ever_written(): void
    {
        $this->walkToTheEnd();

        $this->assertSame(['booking'], DB::table('occupancies')->pluck('cause')->unique()->values()->all(),
            'transit_out, transit_back, servicing, transfer (ADR 0011/0012) are never created; inspection does not start servicing');
    }
}
