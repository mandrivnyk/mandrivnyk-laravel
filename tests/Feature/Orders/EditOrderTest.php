<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\EditedOrder;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Actions\OrderDiscountLimit;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Actions\OrderLineRefused;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\DiscountReason;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Pricing\PriceCalculator;
use App\Modules\Rental\Pricing\Tariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * docs/tasks/P-132-edit-order.md, the operation. Prices are never typed in:
 * they come from `PriceCalculator` called on a `Tariff` built from the same
 * step table the fixture stores.
 */
class EditOrderTest extends TestCase
{
    use RefreshDatabase;

    private const TIERS = [1 => 500.40, 2 => 900.60, 3 => 1250.60, 4 => 1500, 5 => 1700];

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
    }

    private function product(string $slug = 'tent'): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => "Намет {$slug}"]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach (self::TIERS as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $product;
    }

    private function calc(int $days, int $qty = 1): float
    {
        return (new PriceCalculator)->total(new Tariff(self::TIERS, tierCount: 5, priceNext: 150), $days, $qty);
    }

    private function client(string $name = 'Іван', string $phone = '+38 (067) 123-45-67'): Client
    {
        return Client::create(['name' => $name, 'phone' => $phone, 'phone_key' => substr(preg_replace('/\D+/', '', $phone), -9), 'source_site' => 'prokat']);
    }

    private function line(CatalogueProduct $p, string $from, string $to, int $qty = 1, ?int $itemId = null): array
    {
        return ['item_id' => $itemId, 'product_id' => $p->id, 'date_from' => $from, 'date_to' => $to, 'quantity' => $qty];
    }

    /** An order of ours with one line per product given, 3 days each (2030-02-05..08). */
    private function ours(CatalogueProduct ...$products): Order
    {
        $lines = array_map(fn ($p) => ['product_id' => $p->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1], $products);

        return (new CreateOrder)($this->manager, $this->client()->id, null, $lines)->order->fresh();
    }

    /** The lines as an edit payload that changes nothing. */
    private function same(Order $order): array
    {
        return OrderItem::where('order_id', $order->id)->orderBy('id')->get()->map(fn ($i) => [
            'item_id' => $i->id, 'product_id' => $i->catalogue_product_id,
            'date_from' => $i->rentalBooking->date_from->toDateString(), 'date_to' => $i->rentalBooking->date_to->toDateString(),
            'quantity' => (int) $i->quantity,
        ])->all();
    }

    private function edit(Order $order, array $lines, array $args = []): EditedOrder
    {
        return (new EditOrder)($args['actor'] ?? $this->manager, $order, $lines, $args['replace'] ?? null, $args['correct'] ?? null, $args['amount'] ?? null, $args['reason'] ?? null);
    }

    private function sumOfItems(Order $order): float
    {
        return (float) OrderItem::where('order_id', $order->id)->sum('total_price');
    }

    public function test_an_imported_order_is_refused_by_the_operation_and_nothing_is_written(): void
    {
        $a = $this->product();
        $order = $this->ours($a);
        DB::table('orders')->where('id', $order->id)->update(['legacy_id' => 4242]);
        $before = [DB::table('orders')->where('id', $order->id)->first(), DB::table('order_items')->get(), DB::table('rental_bookings')->get(), OrderEvent::count()];

        try {
            // a stale model that still says "ours": the row decides
            $this->edit($order, [$this->line($a, '2030-03-01', '2030-03-04', 2, OrderItem::where('order_id', $order->id)->value('id'))]);
            $this->fail('an imported order must not be edited');
        } catch (ImportedOrderIsReadOnly) {
        }

        $this->assertEquals($before, [DB::table('orders')->where('id', $order->id)->first(), DB::table('order_items')->get(), DB::table('rental_bookings')->get(), OrderEvent::count()]);
    }

    public function test_a_line_can_be_added_removed_and_its_quantity_changed(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $c = $this->product('c');
        $order = $this->ours($a, $b);
        [$ia, $ib] = OrderItem::where('order_id', $order->id)->orderBy('id')->pluck('id')->all();

        // remove b, change a's quantity to 3, add c
        $this->edit($order, [$this->line($a, '2030-02-05', '2030-02-08', 3, $ia), $this->line($c, '2030-02-10', '2030-02-12', 2)]);

        $items = OrderItem::where('order_id', $order->id)->orderBy('id')->get();
        $this->assertSame(2, $items->count());
        $this->assertNull(OrderItem::find($ib));
        $this->assertSame(0, RentalBooking::where('catalogue_product_id', $b->id)->count(), 'the removed line takes its booking');
        $this->assertSame(3, (int) OrderItem::find($ia)->quantity);
        $this->assertSame(3, RentalBooking::find(OrderItem::find($ia)->rental_booking_id)->quantity);
        $this->assertSame($c->id, $items->last()->catalogue_product_id);
        $this->assertSame('Намет c', $items->last()->name_snapshot);
        $this->assertSame($items->count(), RentalBooking::where('order_id', $order->id)->count(), 'one booking per line');
    }

    public function test_the_last_line_cannot_be_removed_and_the_refusal_writes_nothing(): void
    {
        $a = $this->product();
        $b = $this->product('b');
        $order = $this->ours($a, $b);
        $items = OrderItem::where('order_id', $order->id)->orderBy('id')->get();

        // one of two may go ...
        $this->edit($order, [$this->same($order)[0]]);
        $this->assertSame(1, OrderItem::where('order_id', $order->id)->count());

        // ... the last may not
        $events = OrderEvent::count();
        try {
            $this->edit($order, []);
            $this->fail('an order with no line must not exist');
        } catch (OrderEditRefused $e) {
            $this->assertStringContainsString('останню', $e->getMessage());
        }
        $this->assertSame(1, OrderItem::where('order_id', $order->id)->count());
        $this->assertSame(1, RentalBooking::where('order_id', $order->id)->count());
        $this->assertSame($events, OrderEvent::count());
        $this->assertNotNull($items);
    }

    public function test_new_dates_are_priced_by_the_calculator_and_the_total_follows(): void
    {
        $a = $this->product();
        $order = $this->ours($a);
        $item = OrderItem::where('order_id', $order->id)->sole();
        $this->assertEqualsWithDelta($this->calc(3), (float) $order->total_amount, 0.00001);

        // 3 days -> 8 days, past the last step
        $this->edit($order, [$this->line($a, '2030-02-05', '2030-02-13', 2, $item->id)]);

        $item->refresh();
        $booking = RentalBooking::where('order_id', $order->id)->sole();
        $this->assertSame(8, $booking->billed_days);
        $this->assertEqualsWithDelta($this->calc(8, 2), (float) $item->total_price, 0.00001);
        $this->assertEqualsWithDelta($this->calc(8, 2), (float) $booking->total_price, 0.00001);
        $this->assertEqualsWithDelta($this->calc(8, 2), (float) $order->fresh()->total_amount, 0.00001);
        $this->assertSame('2030-02-13', $booking->date_to->toDateString());
    }

    public function test_a_line_left_as_it_was_keeps_its_stored_price_when_the_tariff_moved(): void
    {
        $a = $this->product();
        $b = $this->product('b');
        $order = $this->ours($a, $b);
        $stored = (float) $order->total_amount;
        $a->tariff->tiers()->update(['price' => 9999]);
        $payload = $this->same($order);
        $payload[1]['quantity'] = 2; // only b is touched

        $this->edit($order, $payload);

        $items = OrderItem::where('order_id', $order->id)->orderBy('id')->get();
        $this->assertEqualsWithDelta($this->calc(3), (float) $items[0]->total_price, 0.00001, 'a: not re-priced');
        $this->assertEqualsWithDelta($this->calc(3, 2), (float) $items[1]->total_price, 0.00001, 'b: priced again by the calculator');
        $this->assertEqualsWithDelta($this->calc(3) + $this->calc(3, 2), (float) $order->fresh()->total_amount, 0.00001);
        $this->assertGreaterThan(0, $stored);
    }

    public function test_the_total_is_the_sum_of_the_items_after_every_kind_of_change(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $order = $this->ours($a);
        $id = OrderItem::where('order_id', $order->id)->value('id');

        $steps = [
            [$this->line($a, '2030-02-05', '2030-02-08', 4, $id)],
            [$this->line($a, '2030-02-05', '2030-02-08', 4, $id), $this->line($b, '2030-04-01', '2030-04-10')],
            [$this->line($b, '2030-04-01', '2030-04-02', 1, OrderItem::where('order_id', $order->id)->orderByDesc('id')->value('id'))],
        ];
        foreach ($steps as $lines) {
            $this->edit($order, $lines);
            $this->assertEqualsWithDelta($this->sumOfItems($order), (float) $order->fresh()->total_amount, 0.00001);
            $this->assertEqualsWithDelta((float) RentalBooking::where('order_id', $order->id)->sum('total_price'), $this->sumOfItems($order), 0.00001);
        }
    }

    public function test_a_conflict_is_returned_and_does_not_forbid_the_save(): void
    {
        $a = $this->product();
        $other = $this->ours($a); // 2030-02-05..08
        $mine = (new CreateOrder)($this->manager, $this->client('Інший', '+38 (050) 000-00-01')->id, null, [['product_id' => $a->id, 'date_from' => '2030-06-01', 'date_to' => '2030-06-03', 'quantity' => 1]])->order;
        $item = OrderItem::where('order_id', $mine->id)->sole();

        $edited = $this->edit($mine, [$this->line($a, '2030-02-06', '2030-02-09', 1, $item->id)]);

        $this->assertTrue($edited->hasConflicts());
        $this->assertSame([$other->id], $edited->conflictsByLine[0]->pluck('order_id')->all());
        $this->assertSame('2030-02-06', RentalBooking::where('order_id', $mine->id)->sole()->date_from->toDateString(), 'saved all the same');
    }

    public function test_the_order_never_conflicts_with_itself(): void
    {
        $a = $this->product();
        $order = $this->ours($a);
        $item = OrderItem::where('order_id', $order->id)->sole();

        $edited = $this->edit($order, [$this->line($a, '2030-02-06', '2030-02-09', 1, $item->id)]);

        $this->assertFalse($edited->hasConflicts());
    }

    public function test_the_client_is_replaced_by_an_existing_one(): void
    {
        $a = $this->product();
        $order = $this->ours($a);
        $other = $this->client('Олена', '+38 (050) 777-88-99');
        $original = $order->customer_id;

        $this->edit($order, $this->same($order), ['replace' => $other->id]);

        $this->assertSame($other->id, $order->fresh()->customer_id);
        $this->assertSame(2, Client::count(), 'no new client appears');
        $this->assertSame('Іван', Client::find($original)->name, 'the old client is left as it was');
    }

    public function test_the_current_clients_name_and_phone_are_corrected_in_place(): void
    {
        $a = $this->product();
        $order = $this->ours($a);

        $this->edit($order, $this->same($order), ['correct' => ['name' => ' Іван Петренко ', 'phone' => '+38 (067) 765-43-21']]);

        $client = Client::sole();
        $this->assertSame('Іван Петренко', $client->name);
        $this->assertSame('+38 (067) 765-43-21', $client->phone);
        $this->assertSame('677654321', $client->phone_key, 'the search key follows the phone');
        $this->assertSame($client->id, $order->fresh()->customer_id);
    }

    public function test_a_client_from_legacy_is_not_corrected_in_place_but_can_be_replaced(): void
    {
        $a = $this->product();
        $order = $this->ours($a);
        $client = Client::find($order->customer_id);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => 'prokat', 'legacy_contact_id' => 555]);

        try {
            $this->edit($order, $this->same($order), ['correct' => ['name' => 'Інше', 'phone' => '+38 (067) 765-43-21']]);
            $this->fail('the next client import would undo this');
        } catch (OrderEditRefused $e) {
            $this->assertStringContainsString('старій адмінці', $e->getMessage());
        }
        $this->assertSame('Іван', $client->fresh()->name);

        $this->edit($order, $this->same($order), ['replace' => $this->client('Інший', '+38 (050) 111-22-33')->id]);
        $this->assertNotSame($client->id, $order->fresh()->customer_id);
    }

    public function test_one_way_of_changing_the_client_at_a_time_and_a_blank_correction_is_refused(): void
    {
        $order = $this->ours($this->product());

        foreach ([
            ['replace' => $this->client('X', '+38 (050) 000-00-02')->id, 'correct' => ['name' => 'a', 'phone' => '1']],
            ['correct' => ['name' => 'Тільки імʼя', 'phone' => ' ']],
        ] as $args) {
            try {
                $this->edit($order, $this->same($order), $args);
                $this->fail('expected a refusal');
            } catch (OrderEditRefused) {
            }
        }
        $this->assertSame('Іван', Client::where('id', $order->customer_id)->value('name'));
    }

    public function test_a_discount_without_a_reason_is_not_stored_but_with_one_it_is(): void
    {
        $order = $this->ours($this->product());

        foreach ([['amount' => '150'], ['amount' => 150, 'reason' => ''], ['amount' => '150', 'reason' => 'friend'], ['amount' => '-5', 'reason' => 'manual'], ['amount' => 'abc', 'reason' => 'manual']] as $args) {
            try {
                $this->edit($order, $this->same($order), $args);
                $this->fail('a discount without a ground must not be stored: '.json_encode($args));
            } catch (OrderEditRefused) {
            }
        }
        $this->assertSame('0.0000', $order->fresh()->discount_amount);
        $this->assertNull($order->fresh()->discount_reason);

        $this->edit($order, $this->same($order), ['amount' => '150.5', 'reason' => 'student']);

        $fresh = $order->fresh();
        $this->assertSame('150.5000', $fresh->discount_amount);
        $this->assertSame(DiscountReason::Student, $fresh->discount_reason);
        $this->assertEqualsWithDelta($this->calc(3) - 150.5, (float) $fresh->total_amount, 0.00001, 'P-199: the total is what the client pays, the discount is off');
    }

    /** P-204: 3 days of the fixture product cost 1250.60. Above that the discount is refused, both figures named. */
    public function test_a_discount_above_the_sum_of_the_items_is_refused_naming_both_figures_and_nothing_is_written(): void
    {
        $order = $this->ours($this->product());

        try {
            $this->edit($order, $this->same($order), ['amount' => '1250.61', 'reason' => 'manual']);
            $this->fail('a discount above the items must be refused');
        } catch (OrderEditRefused $e) {
            $this->assertSame('Знижка 1250.61 грн більша за суму позицій 1250.6 грн: замовлення не може коштувати менше за нуль. Знижка не зберігається — зменште її (рівна сумі — можна).', $e->getMessage());
        }

        $fresh = $order->fresh();
        $this->assertSame('0.0000', $fresh->discount_amount);
        $this->assertEqualsWithDelta($this->calc(3), (float) $fresh->total_amount, 0.00001, 'refused, not cut to the sum');
        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->where('type', OrderEventType::Edit->value)->count());
    }

    public function test_a_discount_equal_to_the_sum_of_the_items_passes_and_the_total_is_zero(): void
    {
        $order = $this->ours($this->product());

        $this->edit($order, $this->same($order), ['amount' => '1250.60', 'reason' => 'manual']);

        $fresh = $order->fresh();
        $this->assertSame('1250.6000', $fresh->discount_amount);
        $this->assertSame('0.0000', $fresh->total_amount, 'a hundred percent costs nothing, not less');
    }

    public function test_removing_a_line_under_a_standing_discount_that_now_exceeds_the_items_is_refused(): void
    {
        $order = $this->ours($this->product('a'), $this->product('b'));
        $this->edit($order, $this->same($order), ['amount' => '2000', 'reason' => 'manual']);
        $lines = $this->same($order);

        try {
            $this->edit($order, [$lines[0]], ['amount' => '2000', 'reason' => 'manual']);
            $this->fail('the discount now exceeds the single remaining line');
        } catch (OrderEditRefused) {
        }

        $this->assertCount(2, OrderItem::where('order_id', $order->id)->get());
        $this->assertEqualsWithDelta($this->calc(3, 2) - 2000, (float) $order->fresh()->total_amount, 0.00001);
    }

    public function test_the_limit_is_one_rule_with_an_exact_boundary(): void
    {
        OrderDiscountLimit::assertWithin('100.0000', '100.0000');
        OrderDiscountLimit::assertWithin('100.0000', '0.0000');
        $this->expectException(OrderEditRefused::class);
        OrderDiscountLimit::assertWithin('100.0000', '100.0001');
    }

    public function test_the_total_is_items_minus_discount_when_the_discount_is_set_changed_and_cleared(): void
    {
        $a = $this->product();
        $order = $this->ours($a);
        $item = OrderItem::where('order_id', $order->id)->sole();

        $this->edit($order, $this->same($order), ['amount' => '100', 'reason' => 'student']);
        $this->assertEqualsWithDelta($this->calc(3) - 100, (float) $order->fresh()->total_amount, 0.00001, 'the discount alone moves the total');

        // lines change while the discount stays: the new items less the same discount
        $this->edit($order, [$this->line($a, '2030-02-05', '2030-02-13', 2, $item->id)], ['amount' => '100', 'reason' => 'student']);
        $this->assertEqualsWithDelta($this->calc(8, 2) - 100, (float) $order->fresh()->total_amount, 0.00001, 'the lines change, the discount stays off');

        $this->edit($order, $this->same($order), ['amount' => '250', 'reason' => 'student']);
        $this->assertEqualsWithDelta($this->calc(8, 2) - 250, (float) $order->fresh()->total_amount, 0.00001);

        $this->edit($order, $this->same($order), []);
        $this->assertEqualsWithDelta($this->calc(8, 2), (float) $order->fresh()->total_amount, 0.00001, 'no discount, back to the items');
    }

    /** P-199: the imported orders (14 of 14 with a discount) satisfy total = items - discount and never total = items. */
    public function test_the_rule_matches_the_imported_ratio_on_a_set_of_orders_with_a_discount(): void
    {
        $p = $this->product();
        $discounts = ['10', '50', '100', '150.5', '200', '300', '25', '75', '120', '90', '5', '60', '33', '400'];
        $this->assertCount(14, $discounts);

        $equalToItemsLessDiscount = $equalToItems = 0;
        foreach ($discounts as $discount) {
            $order = $this->ours($p);
            $this->edit($order, $this->same($order), ['amount' => $discount, 'reason' => 'manual']);
            $order = $order->fresh();
            $items = $this->sumOfItems($order);
            $equalToItemsLessDiscount += abs((float) $order->total_amount - ($items - (float) $discount)) < 0.00001 ? 1 : 0;
            $equalToItems += abs((float) $order->total_amount - $items) < 0.00001 ? 1 : 0;
        }

        $this->assertSame(14, $equalToItemsLessDiscount);
        $this->assertSame(0, $equalToItems);
    }

    /** P-199: shipping is paid by the recipient to the carrier on receipt (owner, 2026-10-10); it is never in the total. */
    public function test_shipping_is_not_in_the_total(): void
    {
        $order = $this->ours($this->product());
        DB::table('orders')->where('id', $order->id)->update(['shipping_amount' => 70]);

        $this->edit($order->fresh(), $this->same($order), ['amount' => '100', 'reason' => 'student']);

        $fresh = $order->fresh();
        $this->assertSame('70.0000', $fresh->shipping_amount, 'the column is left as it was');
        $this->assertEqualsWithDelta($this->calc(3) - 100, (float) $fresh->total_amount, 0.00001, 'items - discount, no shipping');
    }

    public function test_a_zero_discount_clears_the_reason(): void
    {
        $order = $this->ours($this->product());
        $this->edit($order, $this->same($order), ['amount' => '100', 'reason' => DiscountReason::Military]);

        $this->edit($order, $this->same($order), ['amount' => '0', 'reason' => DiscountReason::Military]);

        $this->assertNull($order->fresh()->discount_reason);
        $this->assertSame('0.0000', $order->fresh()->discount_amount);
    }

    public function test_deposits_and_the_fleet_are_not_touched(): void
    {
        $a = $this->product();
        $b = $this->product('b');
        $order = $this->ours($a);
        DB::table('deposits')->insert(['order_id' => $order->id, 'kind' => 'cash', 'status' => 'expected', 'expected_amount' => '1000.00', 'created_at' => now(), 'updated_at' => now()]);
        $snapshot = fn () => [
            DB::table('deposits')->get()->all(), DB::table('fleet_units')->get()->all(), DB::table('occupancies')->get()->all(),
            DB::table('rental_booking_events')->get()->all(), DB::table('fleet_unit_events')->get()->all(),
            DB::table('rental_bookings')->whereNotNull('deposit_amount')->pluck('deposit_amount', 'id')->all(),
        ];
        $before = $snapshot();
        $item = OrderItem::where('order_id', $order->id)->sole();

        $this->edit($order, [$this->line($b, '2030-05-01', '2030-05-09', 2, $item->id), $this->line($a, '2030-05-01', '2030-05-02')], ['amount' => '10', 'reason' => 'manual', 'replace' => $this->client('Y', '+38 (050) 000-00-03')->id]);

        $this->assertEquals($before, $snapshot());
        $this->assertSame(1, DB::table('deposits')->count());
    }

    public function test_status_is_not_changed_by_editing(): void
    {
        $a = $this->product();
        $order = $this->ours($a);
        (new TransitionOrder)($order, OrderStatus::Paid, $this->manager);
        $order->refresh();
        $item = OrderItem::where('order_id', $order->id)->sole();

        $this->edit($order, [$this->line($a, '2030-03-01', '2030-03-04', 2, $item->id)]);

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertSame(1, OrderEvent::where('order_id', $order->id)->where('type', OrderEventType::Transition->value)->count(), 'no transition event from an edit');
        $this->assertNull(OrderEvent::where('order_id', $order->id)->where('type', OrderEventType::Edit->value)->sole()->to_status);
    }

    public function test_every_save_leaves_an_edit_event_with_the_actor_and_the_time_and_an_empty_save_none(): void
    {
        $a = $this->product();
        $order = $this->ours($a);
        $item = OrderItem::where('order_id', $order->id)->sole();
        $other = User::factory()->fullAccess()->create();

        $this->edit($order, [$this->line($a, '2030-03-01', '2030-03-04', 1, $item->id)], ['actor' => $other]);
        $this->edit($order, $this->same($order), ['amount' => '5', 'reason' => 'manual']);
        $unchanged = $this->edit($order, $this->same($order), ['amount' => '5', 'reason' => 'manual']);

        $this->assertFalse($unchanged->changed());
        $events = OrderEvent::where('order_id', $order->id)->where('type', OrderEventType::Edit->value)->orderBy('id')->get();
        $this->assertCount(2, $events, 'two real changes, the repeat wrote nothing');
        $this->assertSame($other->id, $events[0]->actor_id);
        $this->assertSame($this->manager->id, $events[1]->actor_id);
        $this->assertSame('позиції', $events[0]->note);
        $this->assertSame('знижка', $events[1]->note);
        foreach ($events as $e) {
            $this->assertNotNull($e->occurred_at);
            $this->assertNull($e->from_status);
            $this->assertNull($e->to_status);
        }
    }

    public function test_a_line_of_another_order_cannot_be_named(): void
    {
        $a = $this->product();
        $mine = $this->ours($a);
        $theirs = $this->ours($a);
        $foreign = OrderItem::where('order_id', $theirs->id)->value('id');

        try {
            $this->edit($mine, [$this->line($a, '2030-09-01', '2030-09-02', 5, $foreign)]);
            $this->fail('a forged item_id must be refused');
        } catch (OrderEditRefused) {
        }
        $this->assertSame(1, (int) OrderItem::find($foreign)->quantity);
        $this->assertSame(2, OrderItem::count());
    }

    public function test_a_booking_with_fleet_history_is_not_changed_or_removed(): void
    {
        $a = $this->product();
        $b = $this->product('b');
        $order = $this->ours($a, $b);
        $items = OrderItem::where('order_id', $order->id)->orderBy('id')->get();
        RentalBookingEvent::create(['booking_id' => $items[0]->rental_booking_id, 'location_id' => Location::value('id'), 'to_status' => 'issued', 'occurred_at' => now()]);

        foreach ([
            [$this->line($a, '2030-03-01', '2030-03-02', 1, $items[0]->id), $this->line($b, '2030-02-05', '2030-02-08', 1, $items[1]->id)],
            [$this->line($b, '2030-02-05', '2030-02-08', 1, $items[1]->id)],
        ] as $lines) {
            try {
                $this->edit($order, $lines);
                $this->fail('the fleet history must stop this');
            } catch (OrderEditRefused) {
            }
        }
        $this->assertSame(2, OrderItem::where('order_id', $order->id)->count());
        $this->assertSame(1, RentalBookingEvent::count());
        $this->assertSame('2030-02-05', RentalBooking::find($items[0]->rental_booking_id)->date_from->toDateString());
    }

    public function test_a_line_nobody_prices_is_refused_before_anything_is_written(): void
    {
        $a = $this->product();
        $bare = CatalogueProduct::create(['slug' => 'bare', 'is_rentable' => true, 'servicing_days' => 1]);
        $order = $this->ours($a);
        $events = OrderEvent::count();

        $this->expectException(OrderLineRefused::class);
        try {
            $this->edit($order, [...$this->same($order), $this->line($bare, '2030-03-01', '2030-03-02')]);
        } finally {
            $this->assertSame(1, OrderItem::where('order_id', $order->id)->count());
            $this->assertSame($events, OrderEvent::count());
        }
    }

    /**
     * P-211: the refusals above are caught by class; the person reads the words. The three that state a rule
     * of the edit (a discount needs a ground, one way of changing the client, the fleet's data is not the order's).
     */
    public function test_the_refusals_that_state_a_rule_say_it_in_words(): void
    {
        $say = function (callable $attempt): string {
            try {
                $attempt();
            } catch (OrderEditRefused $e) {
                return $e->getMessage();
            }
            $this->fail('refusal expected');
        };
        $order = $this->ours($this->product());

        $discount = $say(fn () => $this->edit($order, $this->same($order), ['amount' => '150']));
        $this->assertStringContainsString('Знижка без причини не зберігається', $discount);
        $this->assertStringContainsString('вкажіть причину', $discount);

        $both = $say(fn () => $this->edit($order, $this->same($order), ['replace' => $this->client('X', '+38 (050) 000-00-02')->id, 'correct' => ['name' => 'a', 'phone' => '1']]));
        $this->assertStringContainsString('або замінюють іншим, або виправляють на місці', $both);

        $a = $this->product('fleet-a');
        $fleet = $this->ours($a);
        $item = OrderItem::where('order_id', $fleet->id)->sole();
        RentalBookingEvent::create(['booking_id' => $item->rental_booking_id, 'location_id' => Location::value('id'), 'to_status' => 'issued', 'occurred_at' => now()]);
        $inFleet = $say(fn () => $this->edit($fleet, [$this->line($a, '2030-03-01', '2030-03-02', 1, $item->id)]));
        $this->assertStringContainsString('з видачею чи поверненням у парку', $inFleet);
        $this->assertStringContainsString('це дані парку, а не замовлення', $inFleet);
    }
}
