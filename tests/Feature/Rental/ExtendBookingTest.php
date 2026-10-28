<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Actions\ExtendBooking;
use App\Modules\Rental\Actions\ExtendedBooking;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\BookingNotExtendable;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Pricing\PriceCalculator;
use App\Modules\Rental\Pricing\Tariff;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P-176: a rental is extended by its own action. The unit never leaves its occupancy, no return and
 * no second issue are written, the money follows the one pricing rule, the deposit stays, a clash
 * with another booking is shown and not refused (ADR 0010). "Today" is pinned: overdue is the point.
 */
class ExtendBookingTest extends TestCase
{
    use RefreshDatabase;

    private const TIERS = [1 => 500.40, 2 => 900.60, 3 => 1250.60, 4 => 1500, 5 => 1700];

    private User $manager;

    private Location $location;

    private CatalogueProduct $tent;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2030-02-06 10:00:00');
        $this->location = Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->tent = CatalogueProduct::create(['slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $this->tent->id, 'locale' => 'uk', 'name' => 'Намет']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $this->tent->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach (self::TIERS as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    protected function tearDown(): void
    {
        try {
            CarbonImmutable::setTestNow();
        } finally {
            parent::tearDown();
        }
    }

    private function calc(int $days, int $qty = 1): float
    {
        return (new PriceCalculator)->total(new Tariff(self::TIERS, tierCount: 5, priceNext: 150), $days, $qty);
    }

    private function unit(string $no): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no, 'size' => null,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function client(): int
    {
        return DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A real order of ours with one line, 2030-02-05..08 (3 days) unless said otherwise. */
    private function booking(string $from = '2030-02-05', string $to = '2030-02-08', int $qty = 1): RentalBooking
    {
        $order = (new CreateOrder)($this->manager, $this->client(), null, [
            ['product_id' => $this->tent->id, 'date_from' => $from, 'date_to' => $to, 'quantity' => $qty],
        ])->order;

        return RentalBooking::where('order_id', $order->id)->sole();
    }

    private function issued(string $from = '2030-02-05', string $to = '2030-02-08', string $unitNo = 'T-1'): array
    {
        $booking = $this->booking($from, $to);
        $unit = $this->unit($unitNo);
        app(IssueUnit::class)($booking, $unit, $this->manager);

        return [$booking->fresh(), $unit];
    }

    private function extend(RentalBooking $booking, string $to, string $reason = 'Клієнт подзвонив'): ExtendedBooking
    {
        return app(ExtendBooking::class)($booking, $to, $this->manager, $reason);
    }

    public function test_the_booking_and_its_occupancy_move_together(): void
    {
        [$booking, $unit] = $this->issued();

        $this->extend($booking, '2030-02-12');

        $this->assertSame('2030-02-12', $booking->fresh()->date_to->toDateString());
        $this->assertSame('2030-02-12', Occupancy::sole()->planned_to->toDateString());
        $this->assertSame('2030-02-05', Occupancy::sole()->planned_from->toDateString(), 'the start is not touched');
    }

    public function test_the_unit_never_leaves_and_no_return_or_second_issue_is_written(): void
    {
        [$booking, $unit] = $this->issued();
        $occupancy = Occupancy::sole();
        $actualFrom = $occupancy->actual_from;
        $unitEvents = FleetUnitEvent::where('fleet_unit_id', $unit->id)->pluck('id', 'type')->all();
        $this->assertCount(1, $unitEvents);

        $this->extend($booking, '2030-02-12');

        $this->assertSame(1, Occupancy::count(), 'no second row, no replacement');
        $kept = Occupancy::sole();
        $this->assertSame($occupancy->id, $kept->id);
        $this->assertTrue($actualFrom->equalTo($kept->actual_from));
        $this->assertNull($kept->actual_to);
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);

        $this->assertSame(['issued'], FleetUnitEvent::where('fleet_unit_id', $unit->id)->pluck('type')->map(fn ($t) => $t->value)->all(), 'the unit has no new event: nothing happened to it');
        $this->assertSame(0, RentalBookingEvent::where('booking_id', $booking->id)->where('to_status', BookingStatus::Returned->value)->count());
        $this->assertSame(1, RentalBookingEvent::where('booking_id', $booking->id)->where('to_status', BookingStatus::Issued->value)->where('from_status', BookingStatus::Request->value)->count(), 'exactly one issue, the real one');
        $this->assertTrue(app(UnitAvailability::class)->isOut($unit->fresh()));
        $this->assertFalse(app(UnitAvailability::class)->freeFor($this->tent->id, CarbonImmutable::parse('2030-02-10'), CarbonImmutable::parse('2030-02-10'))->contains('id', $unit->id), 'held through the new days');
    }

    public function test_the_money_is_counted_again_by_the_tariff_for_several_lengths(): void
    {
        foreach ([[4, '2030-02-09'], [5, '2030-02-10'], [8, '2030-02-13']] as $i => [$days, $to]) {
            [$booking] = $this->issued('2030-02-05', '2030-02-08', "T-{$i}");
            $item = OrderItem::where('rental_booking_id', $booking->id)->sole();
            $orderBefore = (float) Order::find($booking->order_id)->total_amount;
            $this->assertEqualsWithDelta($this->calc(3), $orderBefore, 0.0001);

            $done = $this->extend($booking, $to);

            $fresh = $booking->fresh();
            $this->assertSame($days, $fresh->billed_days);
            $this->assertEqualsWithDelta($this->calc($days), (float) $fresh->total_price, 0.0001, "{$days} days");
            $this->assertEqualsWithDelta($this->calc($days), (float) $item->fresh()->total_price, 0.0001);
            $this->assertEqualsWithDelta($this->calc($days), (float) Order::find($booking->order_id)->total_amount, 0.0001, 'the order total follows by the difference');
            $this->assertEqualsWithDelta((new PriceCalculator)->unitPrice(new Tariff(self::TIERS, tierCount: 5, priceNext: 150), $days, false), (float) $fresh->unit_price, 0.0001);
            $this->assertEqualsWithDelta($this->calc(3), (float) $done->wasTotal, 0.0001);
        }
    }

    public function test_a_discount_in_the_order_total_survives_because_the_total_moves_by_the_difference(): void
    {
        [$booking] = $this->issued();
        DB::table('orders')->where('id', $booking->order_id)->update(['total_amount' => $this->calc(3) + 40]);

        $this->extend($booking, '2030-02-09');

        $this->assertEqualsWithDelta($this->calc(4) + 40, (float) Order::find($booking->order_id)->total_amount, 0.0001);
    }

    /** P-199: a real discount on the order, put there the way a manager does (EditOrder, lines untouched). */
    private function discount(RentalBooking $booking, string $amount): void
    {
        $item = OrderItem::where('rental_booking_id', $booking->id)->sole();
        (new EditOrder)($this->manager, Order::find($booking->order_id), [[
            'item_id' => $item->id, 'product_id' => $booking->catalogue_product_id,
            'date_from' => $booking->date_from->toDateString(), 'date_to' => $booking->date_to->toDateString(), 'quantity' => $booking->quantity,
        ]], null, null, $amount, 'student');
    }

    public function test_a_real_discount_stays_off_the_total_after_an_extension(): void
    {
        [$booking] = $this->issued();
        $this->discount($booking, '100');
        $this->assertEqualsWithDelta($this->calc(3) - 100, (float) Order::find($booking->order_id)->total_amount, 0.0001);

        $this->extend($booking, '2030-02-09');

        $this->assertEqualsWithDelta($this->calc(4) - 100, (float) Order::find($booking->order_id)->total_amount, 0.0001, 'items less the same discount (P-199)');
        $this->assertSame('100.0000', Order::find($booking->order_id)->discount_amount);
    }

    public function test_the_deposit_stays_the_same(): void
    {
        [$booking] = $this->issued();
        DB::table('deposits')->insert(['order_id' => $booking->order_id, 'kind' => 'cash', 'status' => 'held', 'expected_amount' => 1900, 'held_amount' => 1900, 'created_at' => now(), 'updated_at' => now()]);
        $order = Order::find($booking->order_id);
        $terms = $order->only(['deposit_document_percent', 'deposit_documents', 'deposit_forms', 'deposit_custom_amount', 'deposit_custom_note']);
        $before = [$booking->deposit_amount, DB::table('deposits')->get()->toArray()];

        $this->extend($booking, '2030-02-13');

        $this->assertSame($before[0], $booking->fresh()->deposit_amount);
        $this->assertEquals($before[1], DB::table('deposits')->get()->toArray());
        $this->assertEquals($terms, Order::find($booking->order_id)->only(array_keys($terms)));
    }

    public function test_it_leaves_an_event_with_the_actor_and_says_what_and_why(): void
    {
        [$booking] = $this->issued();

        $done = $this->extend($booking, '2030-02-12', 'Клієнт подзвонив, здасть у понеділок');

        $event = RentalBookingEvent::findOrFail($done->event->id);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame(BookingStatus::Issued, $event->from_status);
        $this->assertSame(BookingStatus::Issued, $event->to_status);
        $this->assertTrue(now()->equalTo($event->occurred_at));
        $this->assertSame('Продовжено до 12.02.2030 (було 08.02.2030): Клієнт подзвонив, здасть у понеділок', $event->note);

        $orderEvent = OrderEvent::where('order_id', $booking->order_id)->where('type', OrderEventType::Edit->value)->sole();
        $this->assertSame($this->manager->id, $orderEvent->actor_id);
        $this->assertSame($event->note, $orderEvent->note);
    }

    public function test_another_booking_on_the_added_days_is_shown_and_not_refused_nor_touched(): void
    {
        [$booking] = $this->issued();
        $other = $this->booking('2030-02-10', '2030-02-11');
        $before = $other->fresh()->getAttributes();

        $done = $this->extend($booking, '2030-02-12');

        $this->assertSame('2030-02-12', $booking->fresh()->date_to->toDateString(), 'not refused: the thing is already with the client');
        $this->assertSame([$other->id], $done->conflicts->pluck('id')->all());
        $this->assertSame($before, $other->fresh()->getAttributes(), 'the other booking is not displaced');
    }

    public function test_the_days_the_booking_already_had_and_closed_bookings_are_not_a_new_conflict(): void
    {
        [$booking] = $this->issued();
        $this->booking('2030-02-01', '2030-02-08');
        $closed = [$this->booking('2030-02-10', '2030-02-11'), $this->booking('2030-02-10', '2030-02-11')];
        $closed[0]->update(['status' => BookingStatus::Cancelled]);
        $closed[1]->update(['status' => BookingStatus::Returned]);
        $this->booking('2030-02-13', '2030-02-14');

        $done = $this->extend($booking, '2030-02-12');

        $this->assertCount(0, $done->conflicts, 'before the old end, after the new end, cancelled and returned are not conflicts');
        $this->assertCount(0, $done->unitConflicts);
    }

    public function test_a_booking_that_set_aside_this_very_unit_is_named_as_such(): void
    {
        [$booking, $unit] = $this->issued();
        $other = $this->booking('2030-02-10', '2030-02-11');
        $other->update(['status' => BookingStatus::Paid]);
        app(PinUnit::class)($other->fresh(), $unit->fresh(), $this->manager);

        $done = $this->extend($booking, '2030-02-12');

        $this->assertSame([$other->id], $done->conflicts->pluck('id')->all());
        $this->assertSame([$other->id], $done->unitConflicts->pluck('booking_id')->all());
        $this->assertSame('2030-02-11', Occupancy::where('booking_id', $other->id)->sole()->planned_to->toDateString(), 'the pin of the other stays as it was');
    }

    public function test_an_overdue_booking_is_extended_forward(): void
    {
        CarbonImmutable::setTestNow('2030-02-10 10:00:00');
        [$booking, $unit] = $this->issued();
        $free = fn (string $d) => app(UnitAvailability::class)->freeFor($this->tent->id, CarbonImmutable::parse($d), CarbonImmutable::parse($d))->contains('id', $unit->id);
        $this->assertFalse($free('2030-02-11'), 'overdue is held through today and later, before the extension');

        $this->extend($booking, '2030-02-13');

        $this->assertSame('2030-02-13', Occupancy::sole()->planned_to->toDateString());
        $this->assertFalse($free('2030-02-11'));
        $this->assertFalse($free('2030-02-13'));
        $this->assertTrue($free('2030-02-14'), 'past the new end the plan no longer holds it');
    }

    public function test_extending_backwards_in_time_is_allowed_while_it_is_later_than_the_old_end_and_the_unit_stays_held(): void
    {
        CarbonImmutable::setTestNow('2030-02-10 10:00:00');
        [$booking, $unit] = $this->issued();

        $this->extend($booking, '2030-02-09');

        $this->assertSame('2030-02-09', $booking->fresh()->date_to->toDateString());
        $this->assertSame('2030-02-09', Occupancy::sole()->planned_to->toDateString());
        $this->assertTrue(app(UnitAvailability::class)->isOut($unit->fresh()));
        $this->assertFalse(app(UnitAvailability::class)->freeFor($this->tent->id, CarbonImmutable::parse('2030-02-10'), CarbonImmutable::parse('2030-02-12'))->contains('id', $unit->id), 'still overdue: held through today, the rule of P-166 is not changed');
        $this->assertEqualsWithDelta($this->calc(4), (float) $booking->fresh()->total_price, 0.0001);
    }

    /** @return iterable<string, array{0: string}> */
    public static function notLater(): iterable
    {
        yield 'the same day' => ['2030-02-08'];
        yield 'earlier' => ['2030-02-07'];
        yield 'before the start' => ['2030-02-01'];
    }

    #[DataProvider('notLater')]
    public function test_a_shorter_or_equal_end_is_refused_and_nothing_is_written(string $to): void
    {
        [$booking] = $this->issued();
        $snapshot = $this->snapshot($booking);

        try {
            $this->extend($booking, $to);
            $this->fail('refusal expected');
        } catch (BookingNotExtendable $e) {
            $this->assertStringContainsString('return', $e->getMessage());
        }
        $this->assertSame($snapshot, $this->snapshot($booking));
    }

    public function test_only_an_issued_booking_is_extended(): void
    {
        foreach ([BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid, BookingStatus::Cancelled] as $status) {
            $booking = $this->booking();
            $booking->update(['status' => $status]);
            $snapshot = $this->snapshot($booking);
            try {
                $this->extend($booking, '2030-02-12');
                $this->fail("{$status->value} must be refused");
            } catch (BookingNotExtendable) {
            }
            $this->assertSame($snapshot, $this->snapshot($booking), $status->value);
        }

        [$booking] = $this->issued(unitNo: 'T-9');
        app(ReceiveBooking::class)($booking, $this->manager);
        $this->expectException(BookingNotExtendable::class);
        $this->extend($booking->fresh(), '2030-02-12');
    }

    public function test_a_reason_is_required_and_bounded(): void
    {
        [$booking] = $this->issued();
        $snapshot = $this->snapshot($booking);

        foreach (['', '   ', str_repeat('я', ExtendBooking::MAX_REASON + 1)] as $reason) {
            try {
                $this->extend($booking, '2030-02-12', $reason);
                $this->fail('refusal expected');
            } catch (BookingNotExtendable) {
            }
        }
        $this->assertSame($snapshot, $this->snapshot($booking));

        $this->extend($booking, '2030-02-12', str_repeat('я', ExtendBooking::MAX_REASON));
        $this->assertLessThanOrEqual(255, mb_strlen(RentalBookingEvent::latest('id')->first()->note));
    }

    public function test_an_order_from_legacy_is_read_only_and_refused_whole(): void
    {
        [$booking] = $this->issued();
        Order::where('id', $booking->order_id)->update(['legacy_id' => 777]);
        $snapshot = $this->snapshot($booking);

        $this->expectException(ImportedOrderIsReadOnly::class);
        try {
            $this->extend($booking, '2030-02-12');
        } finally {
            $this->assertSame($snapshot, $this->snapshot($booking));
        }
    }

    public function test_a_booking_of_two_moves_every_open_row_whether_issued_or_only_set_aside_and_a_later_issue_takes_the_new_date(): void
    {
        $booking = $this->booking('2030-02-05', '2030-02-08', 2);
        $first = $this->unit('T-1');
        $second = $this->unit('T-2');
        app(IssueUnit::class)($booking, $first, $this->manager);
        app(PinUnit::class)($booking->fresh(), $second, $this->manager);
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status, 'issued on the first unit only (P-162): the second is not out');

        $this->extend($booking->fresh(), '2030-02-12');

        $this->assertSame(['2030-02-12', '2030-02-12'], Occupancy::orderBy('id')->get()->map(fn ($o) => $o->planned_to->toDateString())->all());
        $this->assertCount(2, Occupancy::all());

        app(IssueUnit::class)($booking->fresh(), $second->fresh(), $this->manager);
        $this->assertSame('2030-02-12', Occupancy::where('fleet_unit_id', $second->id)->sole()->planned_to->toDateString());
        $this->assertEqualsWithDelta($this->calc(7, 2), (float) $booking->fresh()->total_price, 0.0001, 'the price counts both pieces');
    }

    public function test_a_row_closed_by_an_inspection_is_history_and_is_left(): void
    {
        [$booking, $unit] = $this->issued();
        Occupancy::query()->update(['actual_to' => now()]);
        Occupancy::create([
            'catalogue_product_id' => $this->tent->id, 'fleet_unit_id' => $unit->id, 'location_id' => $this->location->id,
            'cause' => OccupancyCause::Booking, 'booking_id' => $booking->id,
            'planned_from' => '2030-02-05', 'planned_to' => '2030-02-08', 'actual_from' => now(),
        ]);

        $this->extend($booking, '2030-02-12');

        $this->assertSame('2030-02-08', Occupancy::whereNotNull('actual_to')->sole()->planned_to->toDateString());
        $this->assertSame('2030-02-12', Occupancy::whereNull('actual_to')->sole()->planned_to->toDateString());
    }

    private function snapshot(RentalBooking $booking): array
    {
        return [
            RentalBooking::find($booking->id)->getAttributes(),
            Occupancy::orderBy('id')->get()->map->getAttributes()->all(),
            RentalBookingEvent::count(), FleetUnitEvent::count(), OrderEvent::count(),
            Order::find($booking->order_id)->total_amount,
        ];
    }

    /** P-205: a re-priced extension can be cheaper than the old line (the tariff was cut meanwhile); a fully discounted order must not go below zero. */
    public function test_an_extension_cannot_take_a_fully_discounted_total_below_zero(): void
    {
        [$booking] = $this->issued();
        $this->discount($booking, '1250.60');
        $orderId = $booking->order_id;
        $this->assertSame('0.0000', Order::find($orderId)->total_amount);
        RentalTariff::where('catalogue_product_id', $this->tent->id)->sole()->tiers()->where('day', 4)->update(['price' => 100]);
        $events = OrderEvent::count();

        try {
            $this->extend($booking, '2030-02-09');
            $this->fail('the extension went through; the order total became '.Order::find($orderId)->total_amount);
        } catch (OrderEditRefused $e) {
            $this->assertSame(
                'Продовження прокату: замовлення не може коштувати менше за нуль. Сума була б -1150.6 грн (було 0 грн). Нічого не змінено; зменште знижку, а тоді міняйте.',
                $e->getMessage(),
            );
        }

        $this->assertSame('0.0000', Order::find($orderId)->total_amount);
        $this->assertEqualsWithDelta($this->calc(3), (float) $booking->fresh()->total_price, 0.0001, 'refused whole');
        $this->assertSame($events, OrderEvent::count());
    }

    public function test_an_extension_that_lands_the_total_exactly_on_zero_goes_through(): void
    {
        [$booking] = $this->issued();
        $this->discount($booking, '1000');
        RentalTariff::where('catalogue_product_id', $this->tent->id)->sole()->tiers()->where('day', 4)->update(['price' => 1000]);

        $this->extend($booking, '2030-02-09');

        $this->assertSame('0.0000', Order::find($booking->order_id)->total_amount);
    }
}
