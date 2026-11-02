<?php

namespace Tests\Feature\Sites;

use App\Models\User;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\DeliveryCorrection;
use App\Modules\Orders\Actions\OrderLineParser;
use App\Modules\Orders\Actions\PlaceSiteRequest;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderItemVariantRole;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Messaging\OrderSummary;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Sale\SaleRefused;
use App\Modules\Orders\Sale\UsedForSale;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalLostDemand;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Cart\SaleCartPage;
use App\Modules\Sites\Cart\SaleCartStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-447: a second-hand piece can be bought from its product page. Everything goes through real HTTP, the cart's
 * session and the checkout's own steps; the same order is also asked for twice directly, because the lock that keeps
 * one piece from two buyers lives in the order's transaction and not in either cart.
 *
 * What is held here: the button is a form; a purchase is a `sale` item with the variant's own price and with no
 * booking, no dates and no deposit; the rental half of a mixed cart is untouched; one piece never goes to two
 * unfinished orders, whichever route the second one takes; a finished order lets the piece go; the park is not touched.
 */
class BuyUsedTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private Location $depot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->depot = Location::create(['code' => 'bu', 'name' => 'Bu', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->forProduct('bu-tent', rentable: true, usedPrice: 3700);
        $this->forProduct('bu-bag', rentable: true, usedPrice: 2500);
        $this->forProduct('bu-canister', rentable: false, usedPrice: null, newPrice: 120);
    }

    private function forProduct(string $slug, bool $rentable, ?int $usedPrice, ?int $newPrice = 9000)
    {
        $product = $this->product($slug);
        $product->update(['is_rentable' => $rentable]);
        if ($rentable) {
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 14]);
            for ($day = 1; $day <= 14; $day++) {
                $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
            }
        }
        if ($newPrice !== null) {
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $newPrice, 'is_available' => true, 'sort' => 1]);
        }
        if ($usedPrice !== null) {
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => $usedPrice, 'is_available' => true, 'sort' => 0]);
        }

        return $product;
    }

    private function usedId(string $slug, int $nth = 0): int
    {
        return (int) CatalogueProductVariant::query()->whereHas('product', fn ($q) => $q->where('slug', $slug))->where('condition', 'used')->orderBy('sort')->orderBy('id')->get()[$nth]->id;
    }

    /** P-507: one address, and the id of the VARIANT the visitor picked - no longer the product's slug. */
    private function buy(string $slug, string $prefix = '')
    {
        $product = CatalogueProduct::query()->where('slug', $slug)->first();
        $variant = $product === null ? null : $product->variants()->where('condition', 'used')->orderBy('sort')->orderBy('id')->first();

        return $this->post($this->at($prefix.'/cart/buy/'), ['variant' => (string) ($variant->id ?? 0)]);
    }

    private function walk(string $prefix = '')
    {
        $this->post($this->at($prefix.'/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at($prefix.'/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->get($this->at($prefix.'/checkout/confirm/'))->assertOk();

        return $this->post($this->at($prefix.'/checkout/confirm/'), ['comment' => '']);
    }

    private function lastOrder(): Order
    {
        return Order::query()->latest('id')->firstOrFail();
    }

    private function delivery(): DeliveryCorrection
    {
        return new DeliveryCorrection(DeliveryMethod::Pickup, '', '', '', '');
    }

    public function test_the_used_price_is_a_button_not_only_a_sentence(): void
    {
        $page = $this->get($this->at('/product/bu-tent/'))->assertOk()->getContent();

        $this->assertStringContainsString('3 700', $page);
        $this->assertMatchesRegularExpression('~<form[^>]*class="sale-offers"[^>]*method="post"[^>]*action="[^"]*/cart/buy/"~', $page);
        $this->assertStringContainsString('name="variant" value="'.$this->usedId('bu-tent').'"', $page, 'P-507: the row carries the id of the piece, and the visitor picks it');
        $this->assertStringContainsString('Купити</button>', $page, 'one button buys used and new alike');

        $ru = $this->get($this->at('/ru/product/bu-tent/'))->assertOk()->getContent();
        $this->assertStringContainsString('/ru/cart/buy/', $ru);
        $this->assertStringContainsString('Купить</button>', $ru);
    }

    public function test_a_product_with_no_used_piece_has_no_button(): void
    {
        $this->assertStringNotContainsString('buy-used', $this->get($this->at('/product/bu-canister/'))->assertOk()->getContent());

        CatalogueProductVariant::query()->where('condition', 'used')->whereHas('product', fn ($q) => $q->where('slug', 'bu-bag'))->update(['price' => null]);
        $this->assertStringNotContainsString('buy-used', $this->get($this->at('/product/bu-bag/'))->assertOk()->getContent());

        CatalogueProductVariant::query()->where('condition', 'used')->whereHas('product', fn ($q) => $q->where('slug', 'bu-tent'))->update(['is_available' => false]);
        $this->assertStringNotContainsString('buy-used', $this->get($this->at('/product/bu-tent/'))->getContent());
    }

    /**
     * P-507 (owner, 26.10) changed this on purpose: the page used to be byte for byte the same whether somebody held
     * the piece or not, because the old block only asked whether the product had one at all. The one list shows every
     * variant AND says which of them cannot be bought right now - "show everything that could be, but what is not
     * there cannot be chosen" - so a held piece is now a row that stands and cannot be chosen. The park is still not
     * on the page: this is about a thing already sold, as P-483 made the stock of a new variant a gate.
     */
    public function test_a_piece_somebody_holds_stands_on_the_page_and_cannot_be_chosen(): void
    {
        $free = $this->get($this->at('/product/bu-tent/'))->getContent();
        $this->assertStringContainsString('value="'.$this->usedId('bu-tent').'" required  checked', $free);

        $this->buy('bu-tent');
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $this->flushSession();

        $held = $this->get($this->at('/product/bu-tent/'))->getContent();
        $this->assertStringContainsString('value="'.$this->usedId('bu-tent').'" required disabled', $held, 'the row stands, the choice goes');
        $this->assertStringContainsString('Зараз купити не можна', $held);
        // The button may still stand: this product has a new variant to sell as well, and "no button at all" is the
        // claim of a page where NOTHING can be bought - its own test, in OneListOfWhatIsForSaleTest.
        $this->assertStringNotContainsString('value="'.$this->usedId('bu-tent').'" required  checked', $held);
    }

    public function test_a_purchase_alone_goes_to_an_order_with_a_sale_item_and_nothing_of_a_rental(): void
    {
        $this->buy('bu-tent')->assertStatus(303)->assertRedirect($this->at('/cart/'));
        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('cart__sale-line', $cart);
        $this->assertStringContainsString('Товар bu-tent', $cart);
        $this->assertStringContainsString('3 700', $cart);
        $this->assertStringNotContainsString('cart__line"', $cart, 'no rental line');
        // P-603: the way on posts the ticks and the server sends the visitor to the checkout.
        $this->assertStringContainsString('/cart/select/', $cart, 'the way on is there for a cart of one piece');

        $this->walk()->assertStatus(303)->assertRedirect($this->at('/checkout/success/'));

        $order = $this->lastOrder();
        $this->assertSame(OrderChannel::Site, $order->channel);
        $this->assertSame(OrderStatus::Request, $order->status);
        $items = OrderItem::query()->where('order_id', $order->id)->get();
        $this->assertCount(1, $items);
        $item = $items[0];
        $this->assertSame(OrderItemKind::Sale, $item->kind);
        $this->assertSame($this->usedId('bu-tent'), (int) $item->catalogue_product_variant_id);
        $this->assertSame(OrderItemVariantRole::Piece, $item->variant_role, 'P-542: a used piece bought is the piece itself');
        $this->assertSame(3700.0, (float) $item->unit_price);
        $this->assertSame(1.0, (float) $item->quantity);
        $this->assertSame(3700.0, (float) $item->total_price);
        $this->assertSame(3700.0, (float) $order->total_amount, 'the price of the piece is the order total');
        $this->assertStringEndsWith('(Б/У)', $item->name_snapshot);

        // No dates, no booking, no deposit: nothing of a rental was written for this order.
        $this->assertNull($item->rental_booking_id);
        $this->assertSame(0, RentalBooking::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, DB::table('deposits')->where('order_id', $order->id)->count());
        $this->assertSame(0, RentalLostDemand::query()->count());

        // The manager's card shows it where sales are shown.
        $groups = OrderCardPresenter::itemGroups($order->load('items'));
        $this->assertCount(1, $groups['sale']);
        $this->assertCount(0, $groups['rental']);

        // The trace is on the order: the site said the park was not touched and who must do it.
        $note = $order->events()->where('type', 'comment')->whereNull('actor_id')->value('note');
        $this->assertStringContainsString('Одиницю з парку це замовлення не знімає', (string) $note);
        $this->assertStringContainsString('3700', (string) $note);

        $this->assertStringContainsString('cart__empty', $this->get($this->at('/cart/'))->getContent(), 'the cart is spent, the piece too');
    }

    public function test_the_managers_card_shows_the_purchase_in_the_sale_block_and_what_the_manager_must_do(): void
    {
        $this->buy('bu-tent');
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $order = $this->lastOrder();

        $html = $this->flushSession()->actingAs(User::factory()->fullAccess()->create())
            ->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();

        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xpath = new \DOMXPath($doc);
        $sale = $xpath->query('//div[@data-group="sale"]//tbody/tr');
        $this->assertSame(1, $sale->length, 'one row in the sale block');
        $text = preg_replace('/\s+/u', ' ', $sale->item(0)->textContent);
        $this->assertStringContainsString('Товар bu-tent (Б/У)', $text);
        $this->assertStringContainsString('3 700 грн', $text);
        $this->assertSame(1, $xpath->query('//div[@data-group="rental"][@data-group-empty]')->length, 'the rental block is empty');
        $this->assertStringContainsString('Одиницю з парку це замовлення не знімає', html_entity_decode($html));
        $this->assertStringNotContainsString('Актуальна назва:', $html, 'P-466: our own suffix is not a rename');
    }

    /** P-466: a fresh purchase carries no "current name" label on the day it is made, whichever name of the product it remembered. */
    public function test_a_fresh_purchase_is_not_called_renamed_on_the_card(): void
    {
        $this->plainNames('bu-tent', 'Намет простий', 'Палатка простая');
        $this->plainNames('bu-bag', null, null);

        $this->buy('bu-tent');
        $this->buy('bu-bag');
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $order = $this->lastOrder();
        $this->assertSame(['Намет простий (Б/У)', 'Товар bu-bag (Б/У)'], OrderItem::query()->where('order_id', $order->id)->orderBy('id')->pluck('name_snapshot')->all());

        $html = $this->flushSession()->actingAs(User::factory()->fullAccess()->create())
            ->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        $this->assertStringNotContainsString('Актуальна назва:', $html);

        // the permissive side: rename the page of the product the line was made from, and the label is back
        $line = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->firstOrFail();
        $line->product->translations()->update(['name' => 'Інша сторінка', 'item_name' => 'Інша річ']);
        $html = $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Актуальна назва:'), 'only the renamed product');
    }

    public function test_the_park_is_not_touched_by_a_purchase(): void
    {
        $productId = CatalogueProductVariant::find($this->usedId('bu-tent'))->catalogue_product_id;
        CatalogueProduct::query()->whereKey($productId)->update(['tracks_units' => true]);
        $unit = FleetUnit::create([
            'catalogue_product_id' => $productId, 'inventory_no' => 'BU-1',
            'condition_note' => null, 'current_location_id' => $this->depot->id, 'status' => 'ready', 'acquired_at' => '2024-05-01',
        ]);
        $before = [FleetUnit::count(), $unit->fresh()->status->value, DB::table('fleet_unit_events')->count(), DB::table('occupancies')->count()];

        $this->buy('bu-tent');
        $this->walk()->assertRedirect($this->at('/checkout/success/'));

        $this->assertSame($before, [FleetUnit::count(), $unit->fresh()->status->value, DB::table('fleet_unit_events')->count(), DB::table('occupancies')->count()]);
        $this->assertTrue((bool) CatalogueProductVariant::find($this->usedId('bu-tent'))->is_available, 'the variant stays as it was: its price is the rental deposit too');
    }

    public function test_a_purchase_beside_a_rental_leaves_the_rental_half_as_it_was(): void
    {
        $this->post($this->at('/cart/add/'), ['product' => 'bu-bag', 'from' => '2031-08-12', 'to' => '2031-08-15', 'quantity' => 2])->assertRedirect();
        $this->buy('bu-tent');
        $this->walk()->assertRedirect($this->at('/checkout/success/'));

        $order = $this->lastOrder();
        $this->assertSame(1, RentalBooking::query()->where('order_id', $order->id)->count());
        $kinds = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->pluck('kind')->map(fn ($k) => $k->value)->all();
        $this->assertSame(['rental', 'sale'], $kinds);
        $rent = (float) OrderItem::query()->where('order_id', $order->id)->where('kind', 'rental')->value('total_price');
        $this->assertSame($rent + 3700.0, (float) $order->total_amount);
        $this->assertNotNull(OrderItem::query()->where('order_id', $order->id)->where('kind', 'rental')->value('rental_booking_id'));
        $this->assertNull(OrderItem::query()->where('order_id', $order->id)->where('kind', 'sale')->value('rental_booking_id'));
    }

    public function test_the_same_piece_twice_in_one_cart_is_one_line(): void
    {
        $this->buy('bu-tent');
        $this->buy('bu-tent');
        $this->assertSame(1, substr_count($this->get($this->at('/cart/'))->getContent(), 'cart__sale-line'));
    }

    public function test_a_piece_can_be_taken_out_of_the_cart(): void
    {
        $this->buy('bu-tent');
        $this->get($this->at('/cart/'));
        $this->post($this->at('/cart/unbuy/'), ['piece' => $this->usedId('bu-tent'), '_token' => session()->token()])->assertStatus(303);

        $this->assertStringContainsString('cart__empty', $this->get($this->at('/cart/'))->getContent());
    }

    public function test_a_product_with_nothing_to_sell_changes_nothing(): void
    {
        $this->buy('bu-canister')->assertStatus(303);
        $this->buy('no-such-product')->assertStatus(303);
        $this->post($this->at('/cart/buy/'), [])->assertStatus(303);

        $page = $this->get($this->at('/cart/'))->getContent();
        $this->assertStringContainsString('cart__empty', $page);
        $this->assertStringContainsString('cart__invalid', $page);
    }

    public function test_only_a_used_available_priced_piece_can_be_bought_by_any_door(): void
    {
        $tent = $this->usedId('bu-tent');
        $bag = $this->usedId('bu-bag');
        $newOfTent = (int) CatalogueProductVariant::query()->where('condition', 'new')->whereHas('product', fn ($q) => $q->where('slug', 'bu-tent'))->value('id');
        CatalogueProductVariant::query()->whereKey($tent)->update(['is_available' => false]);
        CatalogueProductVariant::query()->whereKey($bag)->update(['price' => null]);

        // The cart's door: the product is named, the piece is picked by the server.
        foreach (['bu-tent', 'bu-bag'] as $slug) {
            $this->buy($slug)->assertStatus(303);
        }
        $this->assertStringContainsString('cart__empty', $this->get($this->at('/cart/'))->getContent());

        // The order's door: the id of a piece is named, and the order refuses a used one that is not for sale and a new one.
        foreach ([$tent, $bag, $newOfTent, 999999] as $variant) {
            $orders = Order::count();
            try {
                (new PlaceSiteRequest)(['name' => 'А', 'phone' => '+38 (050) 123-45-67'], [], $this->delivery(), null, null, [$variant]);
                $this->fail("variant {$variant} was sold");
            } catch (SaleRefused $e) {
                $this->assertSame($variant, $e->variantId);
            }
            $this->assertSame($orders, Order::count());
        }
    }

    // ----- one piece, one buyer -----

    public function test_a_second_visitor_cannot_even_put_a_held_piece_in_his_cart(): void
    {
        $this->buy('bu-tent');
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $this->flushSession();

        $this->buy('bu-tent')->assertStatus(303);
        $page = $this->get($this->at('/cart/'))->getContent();
        $this->assertStringContainsString('cart__sale-taken', $page);
        $this->assertStringNotContainsString('cart__sale-line', $page);
        $this->assertSame(1, OrderItem::query()->where('kind', 'sale')->count());
    }

    public function test_two_carts_with_the_same_piece_make_one_order_and_the_loser_is_told_and_nothing_of_his_is_written(): void
    {
        // Both visitors have the piece in the cart: the cart is no lock.
        $this->buy('bu-tent');
        $this->post($this->at('/checkout/'), ['name' => 'Перший', 'phone' => '+38 (050) 111-11-11', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $first = $this->app['session']->all();
        $this->flushSession();

        $this->buy('bu-tent');
        $this->post($this->at('/checkout/'), ['name' => 'Другий', 'phone' => '+38 (050) 222-22-22', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $second = $this->app['session']->all();

        // The first one sends; then the second.
        $this->flushSession();
        $this->withSession($first);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/checkout/success/'));
        $orders = Order::count();
        $clients = DB::table('clients')->count();

        $this->flushSession();
        $this->withSession($second);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertStatus(303)->assertRedirect($this->at('/cart/'));

        $this->assertSame($orders, Order::count(), 'the second request wrote no order');
        $this->assertSame($clients, DB::table('clients')->count(), 'nor a client');
        $this->assertSame(1, OrderItem::query()->where('kind', 'sale')->count(), 'one piece, one sale line');
        $page = $this->get($this->at('/cart/'))->getContent();
        $this->assertStringContainsString('cart__sale-taken', $page);
        $this->assertStringNotContainsString('cart__sale-line', $page, 'the piece left his cart');
    }

    public function test_a_refused_piece_takes_the_rental_half_of_the_request_with_it_so_nothing_is_half_written(): void
    {
        $this->buy('bu-tent');
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $orders = Order::count();
        $bookings = RentalBooking::count();
        $this->flushSession();

        $variant = $this->usedId('bu-tent');
        $this->post($this->at('/cart/add/'), ['product' => 'bu-bag', 'from' => '2031-08-12', 'to' => '2031-08-15', 'quantity' => 1]);
        // The piece is put into the cart past the cart's own check, as a visitor whose page was open before the other sent his request.
        $this->withSession(array_merge($this->app['session']->all(), [SaleCartStore::KEY => [$variant]]));
        $this->post($this->at('/checkout/'), ['name' => 'Тест', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/cart/'));

        $this->assertSame($orders, Order::count());
        $this->assertSame($bookings, RentalBooking::count(), 'the rental booking was not written either');
        $this->assertStringContainsString('cart__line', $this->get($this->at('/cart/'))->getContent(), 'the rental line is still in the cart');
    }

    public function test_the_action_refuses_the_same_piece_the_second_time_whoever_asks(): void
    {
        $variant = $this->usedId('bu-tent');
        $contact = ['name' => 'А', 'phone' => '+38 (050) 123-45-67'];

        (new PlaceSiteRequest)($contact, [], $this->delivery(), null, null, [$variant]);
        $this->assertSame([$variant], UsedForSale::held([$variant]));

        $orders = Order::count();
        try {
            (new PlaceSiteRequest)(['name' => 'Б', 'phone' => '+38 (050) 765-43-21'], [], $this->delivery(), null, null, [$variant]);
            $this->fail('the second request for one piece was accepted');
        } catch (SaleRefused $e) {
            $this->assertSame($variant, $e->variantId);
        }
        $this->assertSame($orders, Order::count());
        $this->assertSame(1, OrderItem::query()->where('catalogue_product_variant_id', $variant)->count());
    }

    public function test_the_piece_is_locked_in_the_database_before_it_is_read(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });

        (new PlaceSiteRequest)(['name' => 'А', 'phone' => '+38 (050) 123-45-67'], [], $this->delivery(), null, null, [$this->usedId('bu-tent')]);

        $variantLock = array_keys(array_filter($queries, fn (string $q) => str_contains($q, 'catalogue_product_variants') && str_contains($q, 'for update')));
        $heldRead = array_keys(array_filter($queries, fn (string $q) => str_contains($q, 'from `order_items` as `i`') && str_contains($q, 'for update')));
        $this->assertNotEmpty($variantLock, 'the variant row is read FOR UPDATE');
        $this->assertNotEmpty($heldRead, 'who holds the piece is read FOR UPDATE too, so the latest committed order is seen after the wait');
        $this->assertLessThan(min($heldRead), min($variantLock), 'the lock comes first');
    }

    public function test_a_finished_order_lets_the_piece_go_and_an_unfinished_one_keeps_it(): void
    {
        $variant = $this->usedId('bu-tent');
        (new PlaceSiteRequest)(['name' => 'А', 'phone' => '+38 (050) 123-45-67'], [], $this->delivery(), null, null, [$variant]);

        foreach ([OrderStatus::Request, OrderStatus::Processing, OrderStatus::Verbal, OrderStatus::Paid, OrderStatus::Issued, OrderStatus::Shipped] as $status) {
            DB::table('orders')->where('id', Order::max('id'))->update(['status' => $status->value]);
            $this->assertSame([$variant], UsedForSale::held([$variant]), $status->value.' still holds the piece');
        }

        DB::table('orders')->where('id', Order::max('id'))->update(['status' => OrderStatus::Returned->value]);
        $this->assertSame([], UsedForSale::held([$variant]), 'a finished order has handed the piece over');
        (new PlaceSiteRequest)(['name' => 'Б', 'phone' => '+38 (050) 765-43-21'], [], $this->delivery(), null, null, [$variant]);
        $this->assertSame(2, OrderItem::query()->where('catalogue_product_variant_id', $variant)->count());
    }

    public function test_a_product_with_two_used_pieces_sells_the_next_one_to_the_next_buyer(): void
    {
        $product = CatalogueProduct::query()->where('slug', 'bu-tent')->first();
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 3600, 'is_available' => true, 'sort' => 5]);
        $first = $this->usedId('bu-tent', 0);
        $second = $this->usedId('bu-tent', 1);

        // P-507: the buyer picks the piece, so the next buyer picks the next one - the server no longer chooses
        // (UsedForSale::firstFree has no reader on this path any more, and the report says so).
        $this->post($this->at('/cart/buy/'), ['variant' => (string) $first]);
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $this->flushSession();
        $this->post($this->at('/cart/buy/'), ['variant' => (string) $second]);
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $this->flushSession();
        $this->post($this->at('/cart/buy/'), ['variant' => (string) $first]);

        $this->assertEqualsCanonicalizing([$first, $second], OrderItem::query()->where('kind', 'sale')->pluck('catalogue_product_variant_id')->map(fn ($i) => (int) $i)->all());
        $this->assertStringContainsString('cart__sale-taken', $this->get($this->at('/cart/'))->getContent(), 'the third buyer finds none left');
    }

    public function test_the_manager_ways_of_making_an_order_still_refuse_an_empty_one_and_make_no_sale_lines(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        try {
            (new CreateOrder)(null, null, ['name' => 'А', 'phone' => '+38 (050) 123-45-67'], [], OrderStatus::Request, null, OrderChannel::Site);
        } finally {
            $this->assertSame(0, OrderItem::query()->where('kind', 'sale')->count());
        }
    }

    public function test_the_letter_names_a_purchase_without_dates(): void
    {
        $variant = $this->usedId('bu-tent');
        $placed = (new PlaceSiteRequest)(['name' => 'А', 'phone' => '+38 (050) 123-45-67'], [], $this->delivery(), null, null, [$variant]);

        $lines = OrderSummary::lines($placed->order, 'uk');
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('(Б/У)', $lines[0]['name']);
        $this->assertSame('купівля', $lines[0]['span']);
        $this->assertSame('покупка', OrderSummary::lines($placed->order, 'ru')[0]['span']);
    }

    private function plainNames(string $slug, ?string $uk, ?string $ru): void
    {
        $product = CatalogueProduct::query()->where('slug', $slug)->firstOrFail();
        $product->translations()->where('locale', 'uk')->update(['item_name' => $uk]);
        $product->translations()->where('locale', 'ru')->update(['item_name' => $ru]);
    }

    public function test_a_sale_line_reads_the_name_of_the_thing_in_the_language_of_the_order_not_the_rental_name(): void
    {
        $this->plainNames('bu-tent', 'Намет простий', 'Палатка простая');
        $this->plainNames('bu-bag', 'Сумка проста', 'Сумка простая');

        $this->buy('bu-tent');
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $this->flushSession();
        $this->buy('bu-bag', '/ru');
        $this->walk('/ru')->assertRedirect($this->at('/ru/checkout/success/'));

        $names = OrderItem::query()->where('kind', 'sale')->orderBy('id')->pluck('name_snapshot')->all();
        $this->assertSame(['Намет простий (Б/У)', 'Сумка простая (Б/У)'], $names);
        $this->assertStringNotContainsString('Товар', implode(' ', $names), 'the rental name of the page is not on a sale line');
    }

    public function test_a_product_with_no_plain_name_keeps_the_old_line_name_and_says_so_here(): void
    {
        $this->plainNames('bu-tent', null, null);

        $this->buy('bu-tent');
        $this->walk()->assertRedirect($this->at('/checkout/success/'));

        $this->assertSame('Товар bu-tent (Б/У)', OrderItem::query()->where('kind', 'sale')->value('name_snapshot'));
    }

    public function test_a_rental_line_keeps_the_rental_name_of_the_page(): void
    {
        $this->plainNames('bu-tent', 'Намет простий', 'Палатка простая');
        $product = CatalogueProduct::query()->where('slug', 'bu-tent')->firstOrFail();

        $this->assertSame('Товар bu-tent', OrderLineParser::nameSnapshot($product, 'uk'));
        $this->assertSame('Намет простий', OrderLineParser::itemNameSnapshot($product, 'uk'));
        $this->assertSame('Палатка простая', OrderLineParser::itemNameSnapshot($product, 'ru'));
    }

    public function test_a_line_already_written_is_a_snapshot_and_does_not_follow_a_later_name(): void
    {
        $this->buy('bu-tent');
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $line = OrderItem::query()->where('kind', 'sale')->firstOrFail();
        $this->assertSame('Товар bu-tent (Б/У)', $line->name_snapshot);

        $this->plainNames('bu-tent', 'Намет простий', 'Палатка простая');

        $this->assertSame('Товар bu-tent (Б/У)', $line->fresh()->name_snapshot, 'what the order called the thing on its day stays');
    }

    public function test_the_cart_and_the_confirmation_show_the_name_the_order_line_will_remember(): void
    {
        $this->plainNames('bu-tent', 'Намет простий', 'Палатка простая');
        $this->plainNames('bu-bag', null, null);

        $this->buy('bu-tent');
        $this->buy('bu-bag');
        $this->get($this->at('/cart/'))->assertSee('Намет простий')->assertSee('Товар bu-bag');
        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $confirm = $this->get($this->at('/checkout/confirm/'))->assertOk();

        $shown = collect((new SaleCartPage($this->app->make(SaleCartStore::class), 'uk'))->lines())->pluck('name')->all();
        $this->assertSame(['Намет простий', 'Товар bu-bag'], $shown);
        foreach ($shown as $name) {
            $confirm->assertSee($name);
        }
        $this->walk()->assertRedirect($this->at('/checkout/success/'));

        $remembered = OrderItem::query()->where('kind', 'sale')->orderBy('id')->pluck('name_snapshot')->all();
        $this->assertSame(array_map(fn ($n) => $n.' (Б/У)', $shown), $remembered, 'the cart and the order line read the same');
    }
}
