<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Actions\OrderLineRefused;
use App\Modules\Orders\Actions\OrderTotal;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\CreateOrder as CreateOrderPage;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\WeekendMode;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Pricing\PriceCalculator;
use App\Modules\Rental\Pricing\Tariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\TestCase;

/**
 * docs/tasks/P-86-create-order.md: an order taken by phone in the admin.
 *
 * The expected prices are never typed in: they come from `PriceCalculator`
 * called on a `Tariff` built by hand from the same step table the fixture
 * stores, so a screen that did its own arithmetic would disagree.
 */
class CreateOrderTest extends TestCase
{
    use AssertsNotificationBody;
    use RefreshDatabase;

    private const TIERS = [1 => 500.40, 2 => 900.60, 3 => 1250.60, 4 => 1500, 5 => 1700];

    private const TIER_COUNT = 5;

    private const PRICE_NEXT = 150;

    private Location $location;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->location = Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
    }

    private function product(string $slug = 'tent'): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => "Намет {$slug}"]);
        $tariff = RentalTariff::create([
            'catalogue_product_id' => $product->id, 'currency' => 'UAH',
            'price_next' => self::PRICE_NEXT, 'tier_count' => self::TIER_COUNT, 'weekend_mode' => null,
        ]);
        foreach (self::TIERS as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $product;
    }

    private function calculatorTariff(): Tariff
    {
        return new Tariff(self::TIERS, tierCount: self::TIER_COUNT, priceNext: self::PRICE_NEXT);
    }

    private function client(string $phone = '+38 (067) 123-45-67'): Client
    {
        return Client::create(['name' => 'Іван', 'phone' => $phone, 'phone_key' => substr(preg_replace('/\D+/', '', $phone), -9), 'source_site' => 'prokat']);
    }

    private function line(CatalogueProduct $p, string $from, string $to, int $qty = 1): array
    {
        return ['product_id' => $p->id, 'date_from' => $from, 'date_to' => $to, 'quantity' => $qty];
    }

    /**
     * P-204: the form gives creation no discount, so the only way to drive the rule on this
     * entrance is to put one on the row as it is being created. The same rule as the edit.
     */
    public function test_creation_refuses_a_discount_above_the_items_through_the_same_rule(): void
    {
        $product = $this->product();
        Order::creating(function (Order $order): void {
            $order->discount_amount = '99999';
        });

        try {
            (new CreateOrder)($this->manager, $this->client()->id, null, [$this->line($product, '2030-02-05', '2030-02-08')]);
            $this->fail('expected the discount above the items to be refused');
        } catch (OrderEditRefused $e) {
            $this->assertStringContainsString('99999', $e->getMessage());
        }

        $this->assertSame(0, Order::count(), 'the transaction is rolled back');
    }

    /** P-221: what the caller names is what is written, on the order and on every booking of it. */
    public function test_each_named_channel_is_the_one_written_through_the_real_form(): void
    {
        $product = $this->product();
        $this->actingAs($this->manager);

        foreach (OrderChannel::cases() as $channel) {
            Livewire::test(CreateOrderPage::class)
                ->fillForm([
                    'client_mode' => 'existing', 'client_id' => $this->client()->id, 'channel' => $channel->value,
                    'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $order = Order::latest('id')->first();
            $this->assertSame($channel, $order->channel);
            $this->assertSame($channel->value, RentalBooking::where('order_id', $order->id)->sole()->channel);
        }
        $this->assertSame(3, Order::count());
    }

    public function test_the_form_offers_the_channel_with_the_walk_in_chosen_and_the_page_opens_over_http(): void
    {
        $this->actingAs($this->manager);

        $html = $this->get(OrderResource::getUrl('create'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<select[^>]*wire:model="data\.channel"/', $html);
        foreach (['site', 'phone', 'walk_in'] as $code) {
            $this->assertStringContainsString('value="'.$code.'"', $html);
        }
        Livewire::test(CreateOrderPage::class)->assertFormSet(['channel' => 'walk_in']);
    }

    /** P-221: "Не вказано" is a legal answer; it stores NULL and does not stop the order. */
    public function test_an_unnamed_channel_is_stored_as_nothing_not_as_a_guess(): void
    {
        $product = $this->product();
        $this->actingAs($this->manager);

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_mode' => 'new', 'new_client_name' => 'Без каналу', 'new_client_phone' => '+38 (050) 111-22-33', 'channel' => null,
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::sole();
        $this->assertNull($order->channel);
        $this->assertNull(DB::table('orders')->where('id', $order->id)->value('channel'));
        $this->assertNull(RentalBooking::where('order_id', $order->id)->sole()->channel);
    }

    public function test_the_action_writes_the_channel_it_is_given_and_nothing_when_given_none(): void
    {
        $product = $this->product();
        $client = $this->client();

        $named = (new CreateOrder)($this->manager, $client->id, null, [$this->line($product, '2030-02-05', '2030-02-08')], channel: OrderChannel::Site)->order->fresh();
        $none = (new CreateOrder)($this->manager, $client->id, null, [$this->line($product, '2030-04-05', '2030-04-08')])->order->fresh();

        $this->assertSame(OrderChannel::Site, $named->channel);
        $this->assertNull($none->channel);
    }

    public function test_the_action_has_no_channel_constant_left(): void
    {
        $source = file_get_contents(app_path('Modules/Orders/Actions/CreateOrder.php'));

        $this->assertDoesNotMatchRegularExpression('/OrderChannel::[A-Z]/', $source);
    }

    public function test_an_order_is_created_for_an_existing_client(): void
    {
        $client = $this->client();
        $product = $this->product();

        $created = (new CreateOrder)($this->manager, $client->id, null, [$this->line($product, '2030-02-05', '2030-02-08')]);

        $order = $created->order->fresh();
        $this->assertSame($client->id, $order->customer_id);
        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertNull($order->channel, 'P-221: not named, so not recorded');
        $this->assertSame('prokat', $order->site);
        $this->assertNull($order->legacy_id);
        $this->assertSame(1, Client::count());
    }

    public function test_an_order_is_created_with_a_new_client_through_the_form(): void
    {
        $product = $this->product();
        $this->actingAs($this->manager);

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_mode' => 'new',
                'new_client_name' => 'Олена Нова',
                'new_client_phone' => '+38 (050) 777-88-99',
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 2]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $client = Client::where('name', 'Олена Нова')->sole();
        $this->assertSame('507778899', $client->phone_key);
        $this->assertSame('prokat', $client->source_site->value);
        $order = Order::sole();
        $this->assertSame($client->id, $order->customer_id);
        $this->assertSame(OrderStatus::Processing, $order->status);
    }

    public function test_an_existing_client_is_chosen_through_the_form_and_no_second_one_appears(): void
    {
        $client = $this->client();
        $product = $this->product();
        $this->actingAs($this->manager);

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_mode' => 'existing',
                'client_id' => $client->id,
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($client->id, Order::sole()->customer_id);
        $this->assertSame(1, Client::count());
    }

    public function test_the_phone_search_of_the_form_is_the_clients_search(): void
    {
        $client = $this->client('+38 (067) 123-45-67');

        $found = OrderFormPresenter::clientOptions('0671234567');

        $this->assertSame([$client->id], array_keys($found));
    }

    public function test_a_new_client_needs_a_name_and_a_phone(): void
    {
        $product = $this->product();

        $this->expectException(InvalidArgumentException::class);
        (new CreateOrder)($this->manager, null, ['name' => 'Без телефону', 'phone' => ''], [$this->line($product, '2030-02-05', '2030-02-08')]);
    }

    public function test_one_client_exactly_and_at_least_one_line(): void
    {
        $product = $this->product();
        $client = $this->client();

        foreach ([
            fn () => (new CreateOrder)($this->manager, null, null, [$this->line($product, '2030-02-05', '2030-02-08')]),
            fn () => (new CreateOrder)($this->manager, $client->id, ['name' => 'a', 'phone' => '1'], [$this->line($product, '2030-02-05', '2030-02-08')]),
            fn () => (new CreateOrder)($this->manager, $client->id, null, []),
        ] as $call) {
            try {
                $call();
                $this->fail('expected a refusal');
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(0, Order::count());
    }

    public function test_every_rental_line_makes_one_booking_pointing_at_the_one_location(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');

        $created = (new CreateOrder)($this->manager, $this->client()->id, null, [
            $this->line($a, '2030-02-05', '2030-02-08'),
            $this->line($b, '2030-02-05', '2030-02-08', 3),
            $this->line($a, '2030-03-05', '2030-03-06'),
        ]);

        $order = $created->order;
        $rentalItems = OrderItem::where('order_id', $order->id)->where('kind', OrderItemKind::Rental->value)->get();
        $bookings = RentalBooking::where('order_id', $order->id)->get();

        $this->assertCount(3, $rentalItems);
        $this->assertSame($rentalItems->count(), $bookings->count());
        $this->assertSame($bookings->pluck('id')->sort()->values()->all(), $rentalItems->pluck('rental_booking_id')->sort()->values()->all());
        foreach ($bookings as $booking) {
            $this->assertSame($this->location->id, $booking->pickup_location_id);
            $this->assertSame($this->location->id, $booking->return_location_id);
            $this->assertSame(BookingStatus::Request, $booking->status);
            $this->assertNull($booking->channel, 'P-221: not named, so not recorded');
            $this->assertNull($booking->deposit_amount, 'the deposit is taken at issue, not here');
        }
        $this->assertSame(0, DB::table('deposits')->count());
        $this->assertSame(0, DB::table('occupancies')->count());
        $this->assertSame('Намет a', $rentalItems->first()->name_snapshot);
    }

    public function test_the_line_price_is_what_the_calculator_gives_for_the_same_input(): void
    {
        $product = $this->product();
        $calculator = new PriceCalculator;
        $tariff = $this->calculatorTariff();

        // 3 days inside the steps; 8 days past the last step (price_next); a Friday to Monday weekend.
        $cases = [
            ['2030-02-05', '2030-02-08', 2, 3, false],
            ['2030-02-05', '2030-02-13', 1, 8, false],
            ['2030-01-04', '2030-01-07', 4, 2, true],
        ];

        foreach ($cases as [$from, $to, $qty, $days, $weekend]) {
            $order = (new CreateOrder)($this->manager, $this->client()->id, null, [$this->line($product, $from, $to, $qty)])->order;
            $booking = RentalBooking::where('order_id', $order->id)->sole();
            $item = OrderItem::where('order_id', $order->id)->sole();

            $unit = $calculator->unitPrice($tariff, $days, $weekend);
            $total = $calculator->total($tariff, $days, $qty, $weekend);

            $this->assertSame($days, $booking->billed_days);
            $this->assertSame($weekend, $booking->is_weekend);
            $this->assertEqualsWithDelta($unit, (float) $booking->unit_price, 0.00001);
            $this->assertEqualsWithDelta($total, (float) $booking->total_price, 0.00001);
            $this->assertEqualsWithDelta($unit, (float) $item->unit_price, 0.00001);
            $this->assertEqualsWithDelta($total, (float) $item->total_price, 0.00001);
            $this->assertEqualsWithDelta($total, (float) $order->fresh()->total_amount, 0.00001);
            $this->assertGreaterThan(0, $total);
        }

        fwrite(STDERR, sprintf("\nP86 calculator: 3 days x2 = %s, 8 days x1 = %s, weekend x4 = %s\n",
            $calculator->total($tariff, 3, 2), $calculator->total($tariff, 8, 1), $calculator->total($tariff, 2, 4, true)));
    }

    public function test_a_tariff_with_the_weekend_switched_off_bills_friday_to_monday_by_calendar_days(): void
    {
        $product = $this->product();
        $product->tariff->update(['weekend_mode' => WeekendMode::Disabled]);

        $order = (new CreateOrder)($this->manager, $this->client()->id, null, [$this->line($product->fresh(), '2030-01-04', '2030-01-07')])->order;
        $booking = RentalBooking::where('order_id', $order->id)->sole();

        $this->assertFalse($booking->is_weekend);
        $this->assertSame(3, $booking->billed_days);
        $this->assertEqualsWithDelta((new PriceCalculator)->unitPrice($this->calculatorTariff(), 3), (float) $booking->unit_price, 0.00001);
    }

    public function test_the_order_total_is_the_sum_of_the_line_totals_and_discount_and_shipping_stay_zero(): void
    {
        $a = $this->product('a');
        $b = $this->product('b');
        $calculator = new PriceCalculator;
        $tariff = $this->calculatorTariff();

        $order = (new CreateOrder)($this->manager, $this->client()->id, null, [
            $this->line($a, '2030-02-05', '2030-02-08', 2),
            $this->line($b, '2030-02-05', '2030-02-06'),
        ])->order->fresh();

        $this->assertEqualsWithDelta($calculator->total($tariff, 3, 2) + $calculator->total($tariff, 1, 1), (float) $order->total_amount, 0.00001);
        $this->assertSame('0.0000', $order->discount_amount);
        $this->assertSame('0.0000', $order->shipping_amount);
        $this->assertNull($order->delivery_method);
        // P-199: the total is items less discount (none at creation), and shipping never enters it.
        $this->assertSame(
            OrderTotal::payable((string) OrderItem::where('order_id', $order->id)->sum('total_price'), $order->discount_amount),
            $order->total_amount,
        );
    }

    public function test_money_on_the_form_is_whole_hryvnias(): void
    {
        $product = $this->product();
        $unit = (new PriceCalculator)->unitPrice($this->calculatorTariff(), 3); // 1250.60
        $this->actingAs($this->manager);

        $this->assertNotSame((float) round($unit), $unit, 'the fixture must have kopecks');

        Livewire::test(CreateOrderPage::class)
            ->fillForm(['shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->assertSee('1 251 грн')
            ->assertDontSee('1250.60')
            ->assertDontSee('1 250,60');
    }

    public function test_create_walk_through_the_ladder_leaves_an_event_with_the_actor(): void
    {
        $product = $this->product();
        $order = (new CreateOrder)($this->manager, $this->client()->id, null, [$this->line($product, '2030-02-05', '2030-02-08')])->order;

        $this->assertNull($order->legacy_id);
        $created = OrderEvent::where('order_id', $order->id)->sole();
        $this->assertSame(OrderEventType::Create, $created->type);
        $this->assertSame($this->manager->id, $created->actor_id);
        $this->assertNull($created->from_status);
        $this->assertSame(OrderStatus::Processing, $created->to_status);

        $other = User::factory()->fullAccess()->create();
        $event = (new TransitionOrder)($order, OrderStatus::Verbal, $other, 'підтвердили по телефону');

        $this->assertSame(OrderStatus::Verbal, $order->fresh()->status);
        $this->assertSame(OrderEventType::Transition, $event->type);
        $this->assertSame($other->id, $event->actor_id);
        $this->assertSame(OrderStatus::Processing, $event->from_status);
        $this->assertSame(OrderStatus::Verbal, $event->to_status);
        $this->assertSame(2, OrderEvent::where('order_id', $order->id)->count());
        $this->assertSame($other->id, OrderEvent::where('order_id', $order->id)->latest('id')->first()->actor?->id);
    }

    public function test_the_whole_path_through_the_form_then_a_transition(): void
    {
        $product = $this->product();
        $this->actingAs($this->manager);

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_mode' => 'new', 'new_client_name' => 'Сквозний', 'new_client_phone' => '+38 (063) 111-22-33',
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::sole();
        (new TransitionOrder)($order, OrderStatus::Paid, $this->manager);

        $events = $order->events()->orderBy('id')->get();
        $this->assertSame([OrderEventType::Create, OrderEventType::Transition], $events->pluck('type')->all());
        $this->assertSame([$this->manager->id, $this->manager->id], $events->pluck('actor_id')->all());
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    public function test_status_still_cannot_be_changed_outside_the_transition(): void
    {
        $product = $this->product();
        $order = (new CreateOrder)($this->manager, $this->client()->id, null, [$this->line($product, '2030-02-05', '2030-02-08')])->order;

        $this->expectException(\LogicException::class);
        $order->update(['status' => OrderStatus::Paid]);
    }

    public function test_a_conflict_is_shown_and_does_not_forbid_saving(): void
    {
        $product = $this->product();
        $first = (new CreateOrder)($this->manager, $this->client()->id, null, [$this->line($product, '2030-02-05', '2030-02-08', 4)]);
        $this->assertFalse($first->hasConflicts());

        // The operation: same product, overlapping dates, a quantity nobody has. Saved all the same.
        $second = (new CreateOrder)($this->manager, $this->client('+38 (050) 000-00-01')->id, null, [$this->line($product, '2030-02-07', '2030-02-10', 500)]);

        $this->assertTrue($second->hasConflicts());
        $this->assertSame($first->order->id, $second->conflictsByLine[0]->sole()->order_id);
        $this->assertSame(2, Order::count());
        $this->assertSame(500, RentalBooking::where('order_id', $second->order->id)->sole()->quantity);

        // The screen: the conflict is on the form before saving, and saving still works.
        $this->actingAs($this->manager);
        $form = Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_id' => $this->client('+38 (050) 000-00-02')->id,
                'shared_from' => '2030-02-06', 'shared_to' => '2030-02-07', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->assertSee('На ці дати цей товар уже зайнятий')
            ->assertSee('замовлення №'.$first->order->id);

        $form->call('create')->assertHasNoFormErrors();
        $this->assertSame(3, Order::count());
    }

    public function test_returned_and_non_overlapping_bookings_are_not_conflicts(): void
    {
        $product = $this->product();
        $first = (new CreateOrder)($this->manager, $this->client()->id, null, [$this->line($product, '2030-02-05', '2030-02-08')])->order;
        RentalBooking::where('order_id', $first->id)->update(['status' => BookingStatus::Returned->value]);

        $returned = (new CreateOrder)($this->manager, $this->client('+38 (050) 000-00-03')->id, null, [$this->line($product, '2030-02-05', '2030-02-08')]);
        $apart = (new CreateOrder)($this->manager, $this->client('+38 (050) 000-00-04')->id, null, [$this->line($product, '2030-03-05', '2030-03-08')]);

        $this->assertFalse($returned->hasConflicts());
        $this->assertFalse($apart->hasConflicts());
    }

    public function test_creating_an_order_does_not_touch_imported_ones(): void
    {
        $client = $this->client();
        foreach ([9001, 9002, 9003] as $legacyId) {
            Order::create([
                'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Returned, 'channel' => OrderChannel::Site,
                'currency' => 'UAH', 'total_amount' => '1750', 'discount_amount' => '0', 'shipping_amount' => '0', 'legacy_id' => $legacyId,
            ]);
        }
        $fingerprint = fn () => DB::table('orders')->whereNotNull('legacy_id')->orderBy('id')->get()->toJson();
        $before = $fingerprint();
        $product = $this->product();

        (new CreateOrder)($this->manager, $client->id, null, [$this->line($product, '2030-02-05', '2030-02-08')]);

        $this->assertSame(3, Order::whereNotNull('legacy_id')->count());
        $this->assertSame($before, $fingerprint());
        $this->assertSame(1, Order::whereNull('legacy_id')->count());
    }

    public function test_an_order_cannot_start_without_an_actor_stored(): void
    {
        $product = $this->product();

        $this->expectException(InvalidArgumentException::class);
        (new CreateOrder)(new User, $this->client()->id, null, [$this->line($product, '2030-02-05', '2030-02-08')]);
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, Order::count());
        $this->assertSame(0, OrderItem::count());
        $this->assertSame(0, RentalBooking::count());
        $this->assertSame(0, OrderEvent::count());
    }

    public function test_a_product_that_is_not_rented_out_is_refused_even_when_the_request_skips_the_form(): void
    {
        $product = $this->product('gas');
        $product->update(['is_rentable' => false]);

        try {
            (new CreateOrder)($this->manager, $this->client()->id, null, [$this->line($product, '2030-02-05', '2030-02-08')]);
            $this->fail('expected a refusal');
        } catch (OrderLineRefused $e) {
            $this->assertStringContainsString('Намет gas', $e->getMessage());
        }
        $this->assertNothingStored();

        // Forged state of the form: a product id the picker never offers.
        $this->actingAs($this->manager);
        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_id' => $this->client('+38 (050) 000-00-09')->id,
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->call('create');

        $this->assertNothingStored();
    }

    public function test_a_rental_product_without_a_tariff_is_refused_with_its_name_and_nothing_is_stored(): void
    {
        $product = $this->product('bare');
        $product->tariff->tiers()->delete();
        $product->tariff->delete();
        $good = $this->product('good');

        try {
            (new CreateOrder)($this->manager, $this->client()->id, null, [
                $this->line($good, '2030-02-05', '2030-02-08'),
                $this->line($product->fresh(), '2030-02-05', '2030-02-08'),
            ]);
            $this->fail('expected a refusal');
        } catch (OrderLineRefused $e) {
            $this->assertSame('Для товару «Намет bare» на вибраний строк не налаштовано тариф прокату.', $e->getMessage());
        }
        $this->assertNothingStored();
    }

    public function test_the_form_refuses_a_tariffless_line_and_stores_nothing(): void
    {
        $product = $this->product('bare');
        $product->tariff->tiers()->delete();
        $product->tariff->delete();
        $this->actingAs($this->manager);

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_id' => $this->client()->id,
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->call('create')
            ->assertNotified('Замовлення не збережено');

        $this->assertNothingStored();
    }

    public function test_no_stored_order_has_a_rental_line_priced_at_zero(): void
    {
        $a = $this->product('a');
        $bare = $this->product('bare');
        $bare->tariff->tiers()->delete();
        $bare->tariff->delete();
        $client = $this->client();

        try {
            (new CreateOrder)($this->manager, $client->id, null, [$this->line($bare->fresh(), '2030-02-05', '2030-02-08')]);
        } catch (OrderLineRefused) {
        }
        (new CreateOrder)($this->manager, $client->id, null, [$this->line($a, '2030-02-05', '2030-02-08'), $this->line($a, '2030-01-04', '2030-01-07', 3)]);

        $this->assertSame(2, OrderItem::where('kind', OrderItemKind::Rental->value)->count());
        $this->assertSame(0, OrderItem::where('kind', OrderItemKind::Rental->value)->where('unit_price', '<=', 0)->count());
        $this->assertSame(0, OrderItem::where('kind', OrderItemKind::Rental->value)->where('total_price', '<=', 0)->count());
        $this->assertSame(0, RentalBooking::where('unit_price', '<=', 0)->orWhere('total_price', '<=', 0)->count());
        $this->assertGreaterThan(0, (float) Order::sole()->total_amount);
    }

    public function test_the_create_page_is_for_full_access_only(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $this->get(OrderResource::getUrl('create'))->assertForbidden();

        $this->actingAs($this->manager);
        $this->get(OrderResource::getUrl('create'))->assertOk();
    }

    /** P-211: the title said "not saved"; the person reads which product and why. */
    public function test_the_form_refusal_names_the_product_and_the_missing_tariff(): void
    {
        $product = $this->product('bare');
        $product->tariff->tiers()->delete();
        $product->tariff->delete();
        $this->actingAs($this->manager);

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_id' => $this->client()->id,
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->call('create');

        $this->assertNotificationBody('Замовлення не збережено', 'Намет bare', 'не налаштовано тариф прокату');
    }

    /** P-211: an order made over another one is saved, and the person is told the clash is theirs to settle. */
    public function test_the_created_order_with_a_clash_says_it_is_saved_and_the_decision_is_theirs(): void
    {
        $product = $this->product();
        $client = $this->client();
        (new CreateOrder)($this->manager, $client->id, null, [$this->line($product, '2030-02-05', '2030-02-08')]);
        $this->actingAs($this->manager);

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_id' => $client->id,
                'shared_from' => '2030-02-06', 'shared_to' => '2030-02-09', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->call('create');

        $this->assertNotificationBody('Замовлення '.Order::query()->latest('id')->first()->number.' (провізорний) створено', 'Є накладки з іншими бронюваннями', 'Замовлення збережено; рішення за вами.');
    }

    /** P-211: the notice of a created order names the total the person has just agreed. */
    public function test_the_notice_of_a_created_order_names_its_total(): void
    {
        $product = $this->product();
        $this->actingAs($this->manager);

        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_id' => $this->client()->id,
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->call('create');

        $this->assertNotificationBody('Замовлення '.Order::sole()->number.' (провізорний) створено', 'Сума: '.OrderCardPresenter::money(Order::sole()->total_amount));
    }

    /** P-243: the one place that words the title: no number, the plain title; a real one, named. */
    public function test_the_notice_title_without_a_number_stays_plain(): void
    {
        $this->assertSame('Замовлення створено', OrderCardPresenter::noticeTitle(null, 'створено'));
        $this->assertSame('Замовлення #1009001 створено', OrderCardPresenter::noticeTitle(9001, 'створено'));
    }
}
