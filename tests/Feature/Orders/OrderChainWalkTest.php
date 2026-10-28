<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Actions\CancelBooking;
use App\Modules\Rental\Actions\ConfirmArrival;
use App\Modules\Rental\Actions\DispatchUnit;
use App\Modules\Rental\Actions\InspectUnit;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Actions\ReturnDeposit;
use App\Modules\Rental\Actions\SendBackUnit;
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Exceptions\BookingNotCancellable;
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
 *  - `test_chain_*`   states CORRECT behaviour of links that exist. If one goes red,
 *                     a link broke. A gap that has been closed lives here too (deposit
 *                     P-168, cancellation P-169, transit and servicing P-195): it was flipped, not deleted (P-182).
 *  - `test_BOUNDARY_*` states that two links are NOT connected today.
 *
 * A BOUNDARY test is a guard only if it can go red, and that depends on what it does:
 *
 *  - It WALKS the step it says is disconnected (orderTo, IssueUnit, ReceiveBooking,
 *    InspectUnit, CreateOrder all run in the test). Then connecting the links changes
 *    what it sees and it goes red. Each such test names its tripwire in its docblock.
 *  - Or it asserts that a CAPABILITY is absent (no code anywhere in app/ can do the step).
 *    A row count after a walk that never performs the step proves nothing: it stays zero
 *    whether or not the system can do it. That mistake made the P-168 and P-169 guards
 *    green after both gaps were closed (P-182).
 *
 * When a BOUNDARY test goes red, the gap just closed: flip it into a `test_chain_*`
 * test that walks the step; do not "fix" it back to keep the gap.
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

    // ---- the two gaps that were closed, walked now (P-182) -------------------------------

    public function test_chain_a_deposit_is_taken_at_the_issue_and_returned_after_the_inspection_each_with_the_actor(): void
    {
        $this->orderTo(OrderStatus::Paid);
        app(IssueUnit::class)($this->booking, $this->unit, $this->manager);
        $deposit = app(TakeDeposit::class)($this->order, DepositKind::Cash, $this->manager, 1500.0);

        $this->assertSame(1, $this->rows('deposits'));
        $this->assertSame(DepositStatus::Held, $deposit->fresh()->status);
        $this->assertSame($this->manager->id, $deposit->fresh()->held_by);
        $this->assertSame(1, DB::table('order_events')->where('type', OrderEventType::DepositHeld->value)->count());

        app(ReceiveBooking::class)($this->booking, $this->manager);
        app(InspectUnit::class)($this->unit, FleetUnitStatus::Ready, $this->manager);
        app(ReturnDeposit::class)($deposit, $this->manager);

        $this->assertSame(DepositStatus::Returned, $deposit->fresh()->status);
        $this->assertSame($this->manager->id, $deposit->fresh()->returned_by);
        $this->assertSame(
            [OrderEventType::DepositHeld->value, OrderEventType::DepositReturned->value],
            DB::table('order_events')->whereIn('type', [OrderEventType::DepositHeld->value, OrderEventType::DepositReturned->value])->orderBy('id')->pluck('type')->all(),
        );
        $this->assertSame(0, DB::table('order_events')->whereNull('actor_id')->count());
        $this->assertSame(BookingStatus::Returned, $this->booking->fresh()->status, 'the deposit does not touch the booking');
    }

    /** Cancelling is a step of ITS OWN booking: the walk above ends at "returned", which a cancel would contradict. */
    public function test_chain_a_booking_still_at_request_is_cancelled_with_a_reason_and_an_actor_and_the_order_is_left_alone(): void
    {
        app(CancelBooking::class)($this->booking, $this->manager, CancellationKind::Client, 'Client backed out');

        $this->assertSame(BookingStatus::Cancelled, $this->booking->fresh()->status);
        $event = DB::table('rental_booking_events')->where('booking_id', $this->booking->id)->sole();
        $this->assertSame('request', $event->from_status);
        $this->assertSame('cancelled', $event->to_status);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame('Client backed out', $event->note);
        $this->assertSame(OrderStatus::Processing, $this->order->fresh()->status, 'P-84: cancelling the booking does not move the order');
    }

    public function test_chain_a_booking_that_was_issued_cannot_be_cancelled(): void
    {
        $this->orderTo(OrderStatus::Paid);
        app(IssueUnit::class)($this->booking, $this->unit, $this->manager);

        try {
            app(CancelBooking::class)($this->booking, $this->manager, CancellationKind::Client, 'Too late');
            $this->fail('An issued booking was cancelled.');
        } catch (BookingNotCancellable) {
            $this->assertSame(BookingStatus::Issued, $this->booking->fresh()->status);
            $this->assertSame(0, DB::table('rental_booking_events')->where('to_status', 'cancelled')->count());
        }
    }
    // ---- BOUNDARY: today's gaps, NOT design. Guards, see the header ------------------------

    /** GUARD (walks orderTo twice). Red when: TransitionOrder starts moving the booking or writing its events. */
    public function test_boundar_y_order_status_does_not_move_the_booking(): void
    {
        $this->orderTo(OrderStatus::Verbal);
        $this->orderTo(OrderStatus::Paid);

        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status);
        $this->assertSame(BookingStatus::Request, $this->booking->fresh()->status, 'TransitionOrder writes orders.status only');
        $this->assertSame(0, $this->rows('rental_booking_events'));
    }

    /** GUARD (walks issue, return, inspect). Red when: IssueUnit/ReceiveBooking/InspectUnit start moving orders.status. */
    public function test_boundar_y_issue_and_return_do_not_move_the_order(): void
    {
        $this->orderTo(OrderStatus::Paid);
        app(IssueUnit::class)($this->booking, $this->unit, $this->manager);
        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status, 'IssueUnit changes the booking only');

        app(ReceiveBooking::class)($this->booking, $this->manager);
        app(InspectUnit::class)($this->unit, FleetUnitStatus::Ready, $this->manager);
        $this->assertSame(OrderStatus::Paid, $this->order->fresh()->status, 'after issue and return the order is still paid');
    }

    /** GUARD (setUp runs CreateOrder). Red when: CreateOrder starts writing a booking event or an occupancy. */
    public function test_boundar_y_creating_the_order_gives_its_booking_no_event(): void
    {
        $this->assertSame(0, DB::table('rental_booking_events')->where('booking_id', $this->booking->id)->count());
        $this->assertSame(0, $this->rows('occupancies'));
    }

    /**
     * What the walk of issue, return and inspection writes: `booking` and nothing else. Red when one of the three starts a
     * servicing or transit row by itself. The roads are separate acts of a person and are walked in the next test (P-195).
     */
    public function test_chain_issue_return_and_inspection_write_only_the_booking_cause(): void
    {
        $this->walkToTheEnd();

        $this->assertSame(['booking'], DB::table('occupancies')->pluck('cause')->unique()->values()->all(),
            'inspection to ready does not start servicing; return does not start transit_back');
    }

    /**
     * P-195 (was a BOUNDARY about a capability that was absent, flipped when the gap closed, P-182): the order is sent by post,
     * the arrival is confirmed, the client sends it back, the arrival is confirmed, the shop receives and inspects, and a unit
     * that needs cleaning is in servicing until it is ready. Every row is read from the real tables.
     */
    public function test_chain_the_thing_goes_by_post_and_back_and_each_road_ends_only_by_a_confirmation(): void
    {
        $this->orderTo(OrderStatus::Verbal);
        $this->orderTo(OrderStatus::Paid);
        app(DispatchUnit::class)($this->booking, $this->unit, $this->manager);
        $this->orderTo(OrderStatus::Shipped);
        app(IssueUnit::class)($this->booking, $this->unit, $this->manager);

        $out = DB::table('occupancies')->where('cause', 'transit_out')->sole();
        $this->assertNull($out->actual_to, 'shipped, arrival not confirmed: on the road');
        $this->assertSame(OrderStatus::Shipped, $this->order->fresh()->status, 'the road does not move the order');

        app(ConfirmArrival::class)($this->unit, $this->manager);
        $this->assertNotNull(DB::table('occupancies')->where('cause', 'transit_out')->sole()->actual_to);

        app(SendBackUnit::class)($this->booking, $this->unit, $this->manager);
        $this->assertNull(DB::table('occupancies')->where('cause', 'transit_back')->sole()->actual_to);
        app(ConfirmArrival::class)($this->unit, $this->manager);
        app(ReceiveBooking::class)($this->booking, $this->manager);
        app(InspectUnit::class)($this->unit, FleetUnitStatus::Cleaning, $this->manager);

        $servicing = DB::table('occupancies')->where('cause', 'servicing')->sole();
        $this->assertNull($servicing->actual_to, 'inspected into cleaning: in servicing');
        $this->assertNull($servicing->booking_id);

        app(InspectUnit::class)($this->unit, FleetUnitStatus::Ready, $this->manager);
        $this->assertSame(0, DB::table('occupancies')->whereNull('actual_to')->count(), 'everything is closed by an event');
        $this->assertSame(['booking', 'servicing', 'transit_back', 'transit_out'], DB::table('occupancies')->pluck('cause')->sort()->values()->all());
    }

    /** CAPABILITY: no code in app/ names the `transfer` cause, so nothing can write it (one location: nowhere to move to). Red when one appears. */
    public function test_boundar_y_no_code_can_write_transfer_occupancy(): void
    {
        $hits = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'OccupancyCause.php') {
                continue;
            }
            if (preg_match('/OccupancyCause::Transfer\b|[\'"]transfer[\'"]\s*=>\s*[^,]*cause|[\'"]cause[\'"]\s*=>\s*[\'"]transfer/', file_get_contents($file->getPathname()))) {
                $hits[] = $file->getPathname();
            }
        }

        $this->assertSame([], $hits, 'ADR 0012: the transfer cause is now referenced by app code, but the card forbids it while there is one location (P-195)');
    }
}
