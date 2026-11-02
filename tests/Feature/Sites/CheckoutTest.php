<?php

namespace Tests\Feature\Sites;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Journal\OrderEventsSource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductRelation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalLostDemand;
use App\Modules\Rental\Models\RentalTariff;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-342: the checkout makes a REQUEST through the manager's own `CreateOrder`. Every request below is a
 * real HTTP request through the router and its middleware. That the pages print nothing of the park is
 * also walked by `AvailabilityStaysBehindTheBackendTest`; what is held here is what the checkout does.
 */
class CheckoutTest extends TestCase
{
    use CreatesRealOrder;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const BUSY_FROM = '2031-07-14';

    private const BUSY_TO = '2031-07-17';

    private Location $depot;

    /** The orders the fixture itself needed (a booking has an order); the checkout's are the ones after. */
    private int $fixtureOrders;

    protected function setUp(): void
    {
        parent::setUp();

        $this->depot = Location::create(['code' => 'ck', 'name' => 'Ck', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);

        $category = $this->category('ck-category');
        foreach (['ck-tent' => 5, 'ck-tent-b' => 5, 'ck-tent-c' => 1, 'ck-bag' => null] as $slug => $capacity) {
            $product = $this->product($slug);
            $product->update(['fleet_capacity' => $capacity]);
            if ($slug !== 'ck-bag') {
                $category->products()->attach($product->id, ['sort' => 0]);
                $product->update(['catalogue_category_id' => $category->id]);
            }
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 14]);
            for ($day = 1; $day <= 14; $day++) {
                $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
            }
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
        }
        // The bag is tied to the tent by hand, so it is looked at first as a replacement.
        CatalogueProductRelation::create(['catalogue_product_id' => $this->id('ck-tent'), 'related_product_id' => $this->id('ck-bag'), 'kind' => 'cross']);

        // The tent is taken on the busy dates: 4 of its 5 (a Paid booking, strength 2); the other tent is
        // free; the third one has its single unit taken as well.
        $this->booking('ck-tent', 4, BookingStatus::Paid);
        $this->booking('ck-tent-c', 1, BookingStatus::Verbal);
        $this->fixtureOrders = (int) Order::max('id');
    }

    private function siteOrders()
    {
        return Order::query()->where('channel', 'site')->where('id', '>', $this->fixtureOrders);
    }

    private function id(string $slug): int
    {
        return (int) DB::table('catalogue_products')->where('slug', $slug)->value('id');
    }

    private function booking(string $slug, int $quantity, BookingStatus $status): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $this->id($slug),
            'quantity' => $quantity, 'date_from' => self::BUSY_FROM, 'date_to' => self::BUSY_TO,
            'billed_days' => 3, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 3,
            'status' => $status, 'channel' => 'phone',
            'pickup_location_id' => $this->depot->id, 'return_location_id' => $this->depot->id,
        ]);
    }

    private function inCart(string $slug, string $from, string $to, int $quantity, string $prefix = ''): void
    {
        $this->post($this->at($prefix.'/cart/add/'), ['product' => $slug, 'from' => $from, 'to' => $to, 'quantity' => $quantity])->assertRedirect();
    }

    private function contacts(string $prefix = '', array $over = []): TestResponse
    {
        return $this->post($this->at($prefix.'/checkout/'), $over + ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => 'buyer@example.test']);
    }

    private function delivery(array $fields = [], string $prefix = ''): TestResponse
    {
        return $this->post($this->at($prefix.'/checkout/delivery/'), $fields + ['method' => 'pickup']);
    }

    /** The whole way through, as the browser goes it; returns the response of the last step. */
    private function walk(array $delivery = [], string $comment = '', string $prefix = ''): TestResponse
    {
        $this->contacts($prefix)->assertStatus(303)->assertRedirect($this->at($prefix.'/checkout/delivery/'));
        $this->delivery($delivery, $prefix)->assertStatus(303)->assertRedirect($this->at($prefix.'/checkout/confirm/'));
        $this->get($this->at($prefix.'/checkout/confirm/'))->assertOk();

        return $this->post($this->at($prefix.'/checkout/confirm/'), ['comment' => $comment]);
    }

    private function theOrder(): Order
    {
        return $this->siteOrders()->latest('id')->firstOrFail();
    }

    /** P-603: the ids of the cart's lines, in the order they were put there. */
    private function cartLineIds(): array
    {
        return array_map('strval', array_keys((array) session('prokat.cart', [])));
    }

    /**
     * P-603: a cart of two, one of them unticked. What the order takes is the ticked one; the other is
     * still in the cart afterwards, with its own dates, waiting for an order of its own.
     */
    public function test_the_checkout_takes_the_ticked_lines_and_leaves_the_rest_in_the_cart(): void
    {
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);
        $this->inCart('ck-tent', '2031-09-02', '2031-09-04', 2);
        [$bag, $tent] = $this->cartLineIds();

        // The ticks reach the server the way the cart's own button sends them: everything that IS ticked.
        $this->post($this->at('/cart/select/'), ['lines' => [$bag]])
            ->assertStatus(303)->assertRedirect($this->at('/checkout/'));

        // The cart still SHOWS both - the visitor kept the second on purpose - and counts only the first.
        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('data-line="'.$tent.'"', $cart, 'the unticked line is gone from the page');
        $this->assertSame(2, substr_count($cart, 'class="cart__tick"'));
        $this->assertSame(1, substr_count($cart, 'name="lines[]" value="'.$bag.'" form="cart-select" checked'), 'the ticked line is not ticked on the page');
        $this->assertSame(0, substr_count($cart, 'name="lines[]" value="'.$tent.'" form="cart-select" checked'), 'the unticked line came back ticked');

        $this->walk()->assertStatus(303)->assertRedirect($this->at('/checkout/success/'));

        $order = $this->theOrder();
        $this->assertSame(1, $order->items()->count(), 'the order took more than the ticked line');
        $this->assertSame('ck-bag', CatalogueProduct::whereKey($order->items()->value('catalogue_product_id'))->value('slug'));

        $left = $this->cartLineIds();
        $this->assertSame([$tent], $left, 'what was not ordered did not stay in the cart, or what was ordered stayed');
        // And the one that stayed is ticked again: the choice was about that order, not about this line.
        $this->assertStringContainsString('name="lines[]" value="'.$tent.'" form="cart-select" checked', $this->get($this->at('/cart/'))->getContent());
    }

    /** P-603: the choice is the session's, so it is still there when the page is read again. */
    public function test_the_choice_of_lines_survives_a_reload_and_an_empty_one_bars_the_checkout(): void
    {
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);
        $this->inCart('ck-tent', '2031-09-02', '2031-09-04', 2);
        [$bag, $tent] = $this->cartLineIds();

        $this->post($this->at('/cart/select/'), ['lines' => [$tent], 'stay' => '1'])->assertNoContent();

        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($cart, 'name="lines[]" value="'.$tent.'" form="cart-select" checked'));
        $this->assertSame(0, substr_count($cart, 'name="lines[]" value="'.$bag.'" form="cart-select" checked'));

        // Nothing ticked is nothing to order: the first step sends the visitor back to the cart rather than
        // walking three pages to say so at the end.
        $this->post($this->at('/cart/select/'), ['stay' => '1'])->assertNoContent();
        $this->get($this->at('/checkout/'))->assertStatus(303)->assertRedirect($this->at('/cart/'));
    }

    /**
     * The board's cells by model and column. `$withRequests` false leaves out the cells of a booking that is only a request.
     *
     * @return array{units: array, lane: array, requestCells: int}
     */
    private function unitCells(bool $withRequests = true): array
    {
        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2031-07-01'));
        $cells = [];
        $lane = [];
        $requestCells = 0;
        foreach ($grid['groups'] as $group) {
            foreach ($group['models'] as $model) {
                $cells[$model['product_id']] = array_map(function (array $column) use ($withRequests, &$requestCells) {
                    $kept = [];
                    foreach ($column['cells'] as $day => $cell) {
                        if (($cell['status'] ?? null) === 'request') {
                            $requestCells++;
                            if (! $withRequests) {
                                continue;
                            }
                        }
                        $kept[$day] = $cell;
                    }

                    return $kept;
                }, $model['columns']);
                $lane[$model['product_id']] = $model['lane'];
            }
        }

        return ['units' => $cells, 'lane' => $lane, 'requestCells' => $requestCells];
    }

    public function test_the_whole_way_makes_one_request_through_create_order_and_empties_the_cart(): void
    {
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 2);
        $this->inCart('ck-tent-b', '2031-08-12', '2031-08-14', 1);

        $this->walk(comment: 'Прошу зателефонувати після шостої')->assertStatus(303)->assertRedirect($this->at('/checkout/success/'));

        $order = $this->theOrder();
        $this->assertSame(OrderStatus::Request, $order->status);
        $this->assertSame(OrderChannel::Site, $order->channel);
        $this->assertSame('Прошу зателефонувати після шостої', $order->comment);
        // Only CreateOrder does these: a provisional number, the deposit terms copied from the rule, a priced total.
        $this->assertNotNull($order->number);
        $this->assertNotNull($order->deposit_document_percent);
        $this->assertSame(2, RentalBooking::query()->where('order_id', $order->id)->count());
        $this->assertSame(['request', 'request'], RentalBooking::query()->where('order_id', $order->id)->orderBy('id')->get()->map(fn ($b) => $b->status->value)->all());
        $this->assertSame(2, $order->items()->count());

        $client = Client::query()->findOrFail($order->customer_id);
        $this->assertSame('Тест Покупець', $client->name);
        $this->assertSame('buyer@example.test', $client->email);

        $create = $order->events()->where('type', 'create')->get();
        $this->assertCount(1, $create);
        $this->assertNull($create[0]->actor_id, 'the visitor is no user and no service user stands in for them');
        $this->assertSame(OrderStatus::Request, $create[0]->to_status);

        $this->assertStringContainsString('cart__empty', $this->get($this->at('/cart/'))->getContent(), 'the cart is spent');
        $this->get($this->at('/checkout/'))->assertStatus(303)->assertRedirect($this->at('/cart/'));
    }

    public function test_the_checkout_writes_no_order_of_its_own(): void
    {
        $own = '~(Order::create|Order::query\(\)->create|new Order\b|DB::table\([\'"](orders|rental_bookings|order_items|order_events)|RentalBooking::create|OrderItem::create|OrderEvent::create|->insert\()~';
        $checked = [];
        $files = Finder::create()->files()->in(app_path('Modules/Sites/Checkout'))->name('*.php')
            ->append([app_path('Modules/Sites/Http/Controllers/Prokat/CheckoutController.php'), app_path('Modules/Sites/Cart/CartStore.php')])
            ->append(Finder::create()->files()->in(resource_path('views/sites/prokat/checkout'))->name('*.php'));
        foreach ($files as $file) {
            $checked[] = $file->getFilename();
            $this->assertDoesNotMatchRegularExpression($own, $file->getContents(), "{$file->getPathname()} writes an order of its own");
        }
        $this->assertContains('CheckoutController.php', $checked);
        $this->assertContains('CheckoutStore.php', $checked);

        // The one place that places the request calls CreateOrder, and writes only the lost demand and the conclusion beside it.
        $place = (string) file_get_contents(app_path('Modules/Orders/Actions/PlaceSiteRequest.php'));
        $this->assertStringContainsString('($this->create)(null, null, $contact, $lines, OrderStatus::Request, null, OrderChannel::Site', $place);
        $this->assertDoesNotMatchRegularExpression('~(Order::create|RentalBooking::create|OrderItem::create|Client::create)~', $place);
        $this->assertSame(1, preg_match_all('~OrderEvent::create~', $place), 'one event of its own: the conclusion');
        // And the controller reaches it, and nothing but it, for the write.
        $this->assertStringContainsString('new PlaceSiteRequest', (string) file_get_contents(app_path('Modules/Sites/Http/Controllers/Prokat/CheckoutController.php')));
    }

    public function test_dates_that_are_taken_are_not_refused_and_the_request_holds_nothing(): void
    {
        $this->inCart('ck-tent', self::BUSY_FROM, self::BUSY_TO, 2);
        $before = $this->unitCells(withRequests: false);
        $this->assertSame(0, $this->unitCells()['requestCells'], 'the board shows no request before');
        $liveBefore = RentalBooking::query()->where('status', '!=', 'request')->orderBy('id')->get(['id', 'status', 'quantity'])->toArray();
        $occupanciesBefore = Occupancy::count();
        $lostBefore = RentalLostDemand::count();

        $this->contacts()->assertStatus(303);
        $this->delivery()->assertStatus(303);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertStatus(303)->assertRedirect($this->at('/checkout/success/'));

        $order = $this->theOrder();
        $booking = RentalBooking::query()->where('order_id', $order->id)->sole();
        $this->assertSame(BookingStatus::Request, $booking->status);
        $this->assertSame(1, RentalBooking::query()->where('status', 'request')->where('order_id', $order->id)->count());

        // Holds nothing: no booking stronger than a request, no unit taken, the unit columns of the grid as before.
        $this->assertSame($liveBefore, RentalBooking::query()->where('status', '!=', 'request')->orderBy('id')->get(['id', 'status', 'quantity'])->toArray());
        $this->assertSame($occupanciesBefore, Occupancy::count());
        // The board (P-105) draws every booking that is not cancelled, a request too: the manager sees it there. So the
        // board is NOT identical after; what is, is everything but the request's own four cells (14-17.07) in one seat.
        $after = $this->unitCells(withRequests: false);
        $this->assertSame($before['units'], $after['units'], 'the board without the request is as before');
        $this->assertSame(4, $this->unitCells()['requestCells'], 'and the request is drawn: four days, one seat');

        // The collision is written down: one row, no actor, the numbers the form would show (4 taken of 5, 2 asked).
        $this->assertSame($lostBefore + 1, RentalLostDemand::count());
        $row = RentalLostDemand::query()->latest('id')->first();
        $this->assertNull($row->actor_id);
        $this->assertSame([$this->id('ck-tent'), 2, 4, 5, 1], [$row->catalogue_product_id, $row->asked, $row->taken, $row->capacity, $row->shortfall]);
        $this->assertSame([self::BUSY_FROM, self::BUSY_TO], [$row->date_from->toDateString(), $row->date_to->toDateString()]);
    }

    public function test_the_manager_reads_the_conclusion_on_the_card_and_it_names_the_free_replacements(): void
    {
        $this->inCart('ck-tent', self::BUSY_FROM, self::BUSY_TO, 2);
        $this->contacts();
        $this->delivery();
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertStatus(303);
        $order = $this->theOrder();

        $note = $order->events()->where('type', 'comment')->sole();
        $this->assertNull($note->actor_id);
        $this->assertSame(
            'Позиція «Товар ck-tent» зайнята 14.07 — 17.07.2031 (просять 2, у цей період вже 4 з 5). Вільні на ці дати: Товар ck-bag, Товар ck-tent-b.',
            $note->note,
            'the busy third tent is not offered; the bag tied by hand comes first',
        );
        $this->assertLessThanOrEqual(255, mb_strlen($note->note));

        $page = $this->actingAs(User::factory()->fullAccess()->create())->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        $text = html_entity_decode(strip_tags($page), ENT_QUOTES);
        $this->assertStringContainsString('зайнята 14.07 — 17.07.2031', $text);
        $this->assertStringContainsString('Вільні на ці дати: Товар ck-bag, Товар ck-tent-b.', $text);
    }

    public function test_free_dates_write_no_lost_demand_and_no_conclusion(): void
    {
        $this->inCart('ck-tent', '2031-09-12', '2031-09-15', 2);
        $this->walk()->assertStatus(303);

        $this->assertSame(0, RentalLostDemand::count());
        $this->assertSame(0, $this->theOrder()->events()->where('type', 'comment')->count());
        $this->assertSame(1, $this->theOrder()->events()->count(), 'the create event alone');
    }

    public function test_every_quantity_and_every_date_goes_through_and_the_request_says_how_much_was_asked(): void
    {
        $this->inCart('ck-tent', self::BUSY_FROM, self::BUSY_TO, 1000000);
        $this->walk()->assertRedirect($this->at('/checkout/success/'));

        $this->assertSame(1000000, (int) RentalBooking::query()->where('order_id', $this->theOrder()->id)->sole()->quantity);
        $this->assertSame(1, RentalLostDemand::count());
    }

    public function test_the_three_ways_of_delivery_go_into_their_own_fields(): void
    {
        $cases = [
            'pickup' => [['method' => 'pickup', 'city' => 'Не береться', 'address' => 'Не береться'], [null, null, null, null]],
            'nova_poshta' => [['method' => 'nova_poshta', 'city' => 'Львів', 'branch_name' => 'Відділення 12', 'branch_address' => 'вул. Тестова, 1', 'address' => 'Не береться'], ['Львів', 'Відділення 12', 'вул. Тестова, 1', null]],
            'address' => [['method' => 'address', 'city' => 'Харків', 'address' => 'вул. Дослідна, 5, кв. 7', 'branch_name' => 'Не береться'], ['Харків', null, null, 'вул. Дослідна, 5, кв. 7']],
        ];

        foreach ($cases as $method => [$fields, $expected]) {
            $this->flushSession();
            $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);
            $this->walk($fields)->assertRedirect($this->at('/checkout/success/'));

            $order = $this->theOrder();
            $this->assertSame(DeliveryMethod::from($method), $order->delivery_method, $method);
            $this->assertSame($expected, [$order->delivery_city, $order->delivery_branch_name, $order->delivery_branch_address, $order->delivery_address], $method);
            $this->assertSame(0.0, (float) $order->shipping_amount, 'no shipping is added to the order');
        }

        $this->assertSame(3, $this->siteOrders()->count());
    }

    public function test_a_delivery_without_its_place_is_sent_back_and_nothing_is_stored(): void
    {
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);
        $this->contacts()->assertStatus(303);

        $this->delivery(['method' => 'nova_poshta', 'city' => 'Львів'])->assertStatus(422)->assertSee('Заповніть це поле', false)->assertSee('value="Львів"', false);
        $this->delivery(['method' => 'address', 'city' => 'Харків'])->assertStatus(422);
        $this->delivery(['method' => 'courier'])->assertStatus(422);
        $this->get($this->at('/checkout/confirm/'))->assertStatus(303)->assertRedirect($this->at('/checkout/delivery/'));
        $this->assertSame(0, $this->siteOrders()->count());
    }

    public function test_the_contact_has_a_name_and_a_phone_and_nothing_else_is_asked(): void
    {
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);

        $this->contacts('', ['name' => ' '])->assertStatus(422)->assertSee('Заповніть це поле', false);
        $this->contacts('', ['phone' => '12-34'])->assertStatus(422)->assertSee('не менше дев’яти цифр', false);
        $this->contacts('', ['email' => 'not-an-address'])->assertStatus(422);
        $this->contacts('', ['email' => ''])->assertStatus(303);
    }

    public function test_every_step_needs_a_cart_and_the_step_before(): void
    {
        foreach (['/checkout/', '/checkout/delivery/', '/checkout/confirm/'] as $path) {
            $this->get($this->at($path))->assertStatus(303)->assertRedirect($this->at('/cart/'));
        }
        $this->post($this->at('/checkout/confirm/'), [])->assertStatus(303)->assertRedirect($this->at('/cart/'));

        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);
        $this->get($this->at('/checkout/delivery/'))->assertStatus(303)->assertRedirect($this->at('/checkout/'));
        $this->get($this->at('/checkout/confirm/'))->assertStatus(303)->assertRedirect($this->at('/checkout/'));
        $this->post($this->at('/checkout/confirm/'), [])->assertStatus(303)->assertRedirect($this->at('/checkout/'));
        $this->assertSame(0, $this->siteOrders()->count());

        // success and error hold no state and answer anyone.
        $this->get($this->at('/checkout/success/'))->assertOk();
        $this->get($this->at('/checkout/error/'))->assertOk();
    }

    public function test_the_second_press_on_send_makes_no_second_request(): void
    {
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);
        $this->walk()->assertStatus(303);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertStatus(303)->assertRedirect($this->at('/cart/'));

        $this->assertSame(1, $this->siteOrders()->count());
    }

    public function test_a_fault_while_writing_is_the_error_page_and_leaves_no_half_an_order(): void
    {
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);
        // A line the shop cannot price (the tariff is gone): CreateOrder refuses it before it writes anything.
        RentalTariff::query()->where('catalogue_product_id', $this->id('ck-bag'))->get()->each(function (RentalTariff $t) {
            $t->tiers()->delete();
            $t->delete();
        });

        $this->walk()->assertStatus(303)->assertRedirect($this->at('/checkout/error/'));

        $this->assertSame(0, $this->siteOrders()->count());
        $this->assertStringContainsString('cart__line', $this->get($this->at('/cart/'))->getContent(), 'the cart is kept, so the visitor can try again');
        $this->get($this->at('/checkout/error/'))->assertOk()->assertSee('Не вдалося надіслати заявку');
    }

    public function test_a_line_that_stopped_being_rented_out_on_the_last_step_goes_back_to_the_cart_and_is_no_fault(): void
    {
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);
        $this->inCart('ck-tent-b', '2031-08-12', '2031-08-15', 1);
        $this->contacts()->assertStatus(303);
        $this->delivery()->assertStatus(303);
        $this->get($this->at('/checkout/confirm/'))->assertOk();

        // P-482: the product leaves the rental after the cart has been read and before the order is written.
        $flipped = false;
        DB::listen(function ($query) use (&$flipped) {
            if (! $flipped && str_contains($query->sql, 'is_rentable') && str_contains($query->sql, 'from `catalogue_products`')) {
                $flipped = true;
                DB::table('catalogue_products')->where('slug', 'ck-bag')->update(['is_rentable' => false]);
            }
        });
        Exceptions::fake();

        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertStatus(303)->assertRedirect($this->at('/cart/'));

        $this->assertTrue($flipped, 'the fixture reached the race');
        Exceptions::assertNothingReported();
        $this->assertSame(0, $this->siteOrders()->count());
        $this->assertCount(1, $this->lineIdsOfCart(), 'the cart shows the line that can still be rented');
    }

    private function lineIdsOfCart(): array
    {
        preg_match_all('~data-line="([a-z0-9]+)"~', $this->get($this->at('/cart/'))->assertOk()->getContent(), $m);

        return $m[1];
    }

    public function test_the_russian_checkout_is_the_same_way_in_its_own_language(): void
    {
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1, '/ru');
        $this->get($this->at('/ru/checkout/'))->assertOk()->assertSee('Оформление заявки');

        $this->walk(prefix: '/ru')->assertStatus(303)->assertRedirect($this->at('/ru/checkout/success/'));
        $this->get($this->at('/ru/checkout/success/'))->assertOk()->assertSee('Заявка принята');
        $this->assertSame(OrderChannel::Site, $this->theOrder()->channel);
    }

    public function test_the_cart_leads_to_the_checkout_and_csrf_guards_its_forms(): void
    {
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);
        // P-603: the way on is the SUBMIT of the ticks now - the choice has to reach the server before the
        // first step - so what the cart shows is the form that posts them, not a link to the checkout.
        $this->get($this->at('/cart/'))->assertSee('action="/cart/select/"', false)->assertSee('Оформити заявку');
        $this->get($this->at('/checkout/'))->assertOk()->assertSee('<meta name="robots" content="noindex">', false)->assertSee('name="_token"', false);

        $this->app->detectEnvironment(fn () => 'production');
        $this->contacts()->assertStatus(419);
        $this->delivery()->assertStatus(419);
        $this->post($this->at('/checkout/confirm/'), [])->assertStatus(419);
    }

    public function test_the_session_is_only_where_the_checkout_is_and_the_catalogue_stays_without_cookies(): void
    {
        $category = $this->category('ck-cookie-category');
        foreach (['/', '/ru/', '/product/ck-bag/', '/category/ck-cookie-category/'] as $path) {
            $this->assertSame([], $this->get($this->at($path))->assertOk()->headers->getCookies(), "{$path} must not set a cookie");
        }
        $this->assertSame([], $this->get($this->at('/checkout/success/'))->headers->getCookies(), 'the success page holds no state and needs no session');
        $this->assertNotSame([], $this->get($this->at('/cart/'))->headers->getCookies());
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);
        $this->assertNotSame([], $this->get($this->at('/checkout/'))->headers->getCookies());
    }

    public function test_the_visitor_is_told_a_request_and_nothing_of_the_park_or_of_booking(): void
    {
        $forbidden = ['брон', 'забронюв', 'наявн', 'зайнят', 'вільн', 'свободн', 'доступн', 'залишил', 'осталос', 'налич', 'занят', 'свобод', 'доступ'];
        $words = 0;
        $pages = 0;

        foreach (['', '/ru'] as $prefix) {
            $this->flushSession();
            $this->inCart('ck-tent', self::BUSY_FROM, self::BUSY_TO, 2, $prefix);
            $bodies = [
                $this->get($this->at($prefix.'/checkout/'))->assertOk()->getContent(),
                $this->contacts($prefix, ['name' => ''])->assertStatus(422)->getContent(),
            ];
            $this->contacts($prefix);
            $bodies[] = $this->get($this->at($prefix.'/checkout/delivery/'))->assertOk()->getContent();
            $bodies[] = $this->delivery(['method' => 'address'], $prefix)->assertStatus(422)->getContent();
            $this->delivery([], $prefix);
            $bodies[] = $this->get($this->at($prefix.'/checkout/confirm/'))->assertOk()->getContent();
            $this->post($this->at($prefix.'/checkout/confirm/'), ['comment' => ''])->assertStatus(303);
            $bodies[] = $this->get($this->at($prefix.'/checkout/success/'))->assertOk()->getContent();
            $bodies[] = $this->get($this->at($prefix.'/checkout/error/'))->assertOk()->getContent();

            foreach ($bodies as $body) {
                $this->assertNotSame('', trim($body));
                $text = mb_strtolower(html_entity_decode(strip_tags((string) preg_replace('~<(script|style)\b.*?</\1>~s', '', $body)), ENT_QUOTES));
                foreach ($forbidden as $word) {
                    $words += substr_count($text, $word);
                    $this->assertStringNotContainsString($word, $text, "a checkout page says '{$word}'");
                }
                $pages++;
            }
        }

        $this->assertSame(0, $words);
        $this->assertSame(14, $pages, 'seven pages in each language, all of them met with a filled cart');
        $this->assertSame(2, $this->siteOrders()->count(), 'and the request was made on the taken dates both times');
    }

    public function test_the_checkout_texts_do_not_say_booking_in_either_language(): void
    {
        $files = Finder::create()->files()->in(resource_path('views/sites/prokat/checkout'))->name('*.blade.php');
        $count = 0;
        $scanned = 0;
        foreach ($files as $file) {
            $scanned++;
            $count += preg_match_all('~брон|бронир~iu', (string) preg_replace('/\{\{--.*?--\}\}/s', '', $file->getContents()));
        }
        foreach (['uk', 'ru'] as $locale) {
            $lang = trans('sites', [], $locale);
            $texts = [];
            array_walk_recursive($lang['checkout'], function ($text) use (&$texts) {
                $texts[] = $text;
            });
            $texts[] = $lang['cart']['checkout'];
            $scanned += count($texts);
            $count += preg_match_all('~брон|бронир~iu', implode("\n", $texts));
        }

        $this->assertGreaterThan(40, $scanned, 'the scan found the views and the texts');
        $this->assertSame(0, $count);
    }

    public function test_no_actor_is_for_the_site_channel_alone(): void
    {
        $line = [['product_id' => $this->id('ck-bag'), 'date_from' => '2031-08-12', 'date_to' => '2031-08-15', 'quantity' => 1]];
        $client = ['name' => 'Без Актора', 'phone' => '+38 (050) 123-45-67'];

        foreach ([null, OrderChannel::Phone, OrderChannel::WalkIn] as $channel) {
            try {
                (new CreateOrder)(null, null, $client, $line, OrderStatus::Request, null, $channel);
                $this->fail('an order without an actor was made on the channel '.($channel?->value ?? 'none'));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('without an actor', $e->getMessage());
            }
        }
        $this->assertSame(0, $this->siteOrders()->count(), 'nothing was written');
        $this->assertSame(0, Order::query()->whereNotNull('number')->count(), 'no order of ours, on any channel');

        // The manager's way is as strict as it was: a saved person is needed, an unsaved one is refused.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('needs a stored actor');
        (new CreateOrder)(User::factory()->make(), null, $client, $line, OrderStatus::Request, null, OrderChannel::Site);
    }

    public function test_a_manager_and_the_site_both_come_through_create_order_and_only_the_site_has_no_actor(): void
    {
        $line = [['product_id' => $this->id('ck-bag'), 'date_from' => '2031-08-12', 'date_to' => '2031-08-15', 'quantity' => 1]];
        $manager = User::factory()->fullAccess()->create();

        $byManager = (new CreateOrder)($manager, null, ['name' => 'Дзвінок', 'phone' => '+38 (050) 123-45-67'], $line, OrderStatus::Verbal, null, OrderChannel::Phone)->order;
        $bySite = (new CreateOrder)(null, null, ['name' => 'Сайт', 'phone' => '+38 (050) 123-45-68'], $line, OrderStatus::Request, null, OrderChannel::Site)->order;

        $this->assertSame($manager->id, $byManager->events()->sole()->actor_id);
        $this->assertNull($bySite->events()->sole()->actor_id);
    }

    public function test_the_card_and_the_journal_say_site_where_there_is_no_actor(): void
    {
        $this->inCart('ck-bag', '2031-08-12', '2031-08-15', 1);
        $this->walk()->assertStatus(303);
        $site = $this->theOrder();

        $manager = User::factory()->fullAccess()->create();
        $phone = (new CreateOrder)($manager, null, ['name' => 'Дзвінок', 'phone' => '+38 (050) 123-45-67'], [['product_id' => $this->id('ck-bag'), 'date_from' => '2031-08-12', 'date_to' => '2031-08-15', 'quantity' => 1]], OrderStatus::Verbal, null, OrderChannel::Phone)->order;
        $this->actingAs($manager);

        // The card of the order: the "Хто" cell of the create event.
        $cell = fn (Order $order) => $this->actorCells($this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent());
        $this->assertSame(['сайт'], $cell($site));
        $this->assertSame([$manager->name], $cell($phone));
        $this->assertStringContainsString(OrderCardPresenter::SITE_ACTOR_NOTE, $this->get(OrderResource::getUrl('view', ['record' => $site]))->getContent());

        // The journal of orders (the "стрічка подій"): the author of the same event.
        $entries = (new OrderEventsSource)->entries([$site->events()->sole()->id, $phone->events()->sole()->id]);
        $this->assertSame(['сайт', $manager->name], array_values(array_map(fn ($e) => $e->actor, $entries)));

        // And only for the site: the same emptiness on an order of another channel keeps its old words.
        $other = OrderEvent::create(['order_id' => $phone->id, 'type' => OrderEventType::Comment, 'occurred_at' => now(), 'note' => 'без автора']);
        $this->assertSame(OrderEventsSource::NO_PERSON, (new OrderEventsSource)->entries([$other->id])[$other->id]->actor);
        $this->assertStringContainsString('<td class="fi-orders-actor">'.OrderCardPresenter::NO_ACTOR.'</td>', $this->get(OrderResource::getUrl('view', ['record' => $phone]))->getContent());
    }

    /** @return list<string> the text of every "Хто" cell of the journal block */
    private function actorCells(string $html): array
    {
        preg_match_all('~<td class="fi-orders-actor">([^<]*)</td>~', $html, $m);

        return array_map(fn (string $cell) => trim(html_entity_decode($cell)), $m[1]);
    }
}
