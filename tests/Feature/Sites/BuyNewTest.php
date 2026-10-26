<?php

namespace Tests\Feature\Sites;

use App\Modules\Orders\Actions\DeliveryCorrection;
use App\Modules\Orders\Actions\PlaceSiteRequest;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Orders\Sale\SaleRefused;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-483, pass 2: NEW goods can be bought from the product page. Real HTTP, the cart's session, the checkout's own steps.
 *
 * What is held: the button stands exactly where a new variant is in stock AND priced no lower than the used one; one variant
 * is a price, several are a choice; the number of units is never printed (84 of 107 positive stocks are the supplier's 100);
 * the cart and the order carry the variant's name and price; the order says the stock is the legacy one as of 2026-09-19;
 * a new variant that ran out says its OWN sentence, not the used piece's; used goods sell exactly as before.
 */
class BuyNewTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Location::create(['code' => 'bn', 'name' => 'Bn', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
    }

    /** @param  list<array{0: ?int, 1: int, 2: ?string}>  $news  [stock, price, uk name] of each new variant */
    private function shelf(string $slug, array $news, ?int $used = 6000): void
    {
        $product = $this->product($slug);
        if ($used !== null) {
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => $used, 'is_available' => true, 'sort' => 0]);
        }
        foreach ($news as $i => [$stock, $price, $name]) {
            $variant = CatalogueProductVariant::create([
                'catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $price, 'is_available' => true,
                'stock' => $stock, 'sort' => $i + 1, 'article' => "A-$slug-$i",
            ]);
            if ($name !== null) {
                $variant->translations()->create(['locale' => 'uk', 'name' => $name]);
                $variant->translations()->create(['locale' => 'ru', 'name' => $name.' (ru)']);
            }
        }
    }

    /** The "buy new" form of a product page: the page also lists every variant in its variants block, which is not the offer. */
    private function buyForm(string $page): string
    {
        $this->assertSame(1, preg_match('~<form[^>]*class="buy-new".*?</form>~s', $page, $m), 'the product page has a buy-new form');

        return $m[0];
    }

    private function newId(string $slug, int $nth = 0): int
    {
        return (int) CatalogueProductVariant::query()->whereHas('product', fn ($q) => $q->where('slug', $slug))->where('condition', 'new')->orderBy('sort')->orderBy('id')->get()[$nth]->id;
    }

    private function buyNew(int|string $variant, string $prefix = '')
    {
        return $this->post($this->at($prefix.'/cart/buy-new/'), ['variant' => (string) $variant]);
    }

    private function walk()
    {
        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->get($this->at('/checkout/confirm/'))->assertOk();

        return $this->post($this->at('/checkout/confirm/'), ['comment' => '']);
    }

    private function delivery(): DeliveryCorrection
    {
        return new DeliveryCorrection(DeliveryMethod::Pickup, '', '', '', '');
    }

    // ----- the page -----

    public function test_one_variant_in_stock_is_a_price_and_a_button_and_the_stock_is_never_printed(): void
    {
        $this->shelf('bn-tent', [[7347, 9000, 'Колір: Blue']]);

        $page = $this->get($this->at('/product/bn-tent/'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~<form[^>]*class="buy-new"[^>]*method="post"[^>]*action="[^"]*/cart/buy-new/"~', $page);
        $this->assertStringContainsString('name="variant" value="'.$this->newId('bn-tent').'"', $page);
        $this->assertStringContainsString('Купити нове</button>', $page);
        $this->assertStringContainsString('9 000', $page);
        $this->assertStringContainsString('Колір: Blue', $page);
        $this->assertStringNotContainsString('7347', $page, 'the stock is a gate, not a figure for a page');
        $this->assertStringNotContainsString('type="radio"', $page, 'one variant is not a choice');

        $ru = $this->get($this->at('/ru/product/bn-tent/'))->assertOk()->getContent();
        $this->assertStringContainsString('/ru/cart/buy-new/', $ru);
        $this->assertStringContainsString('Купить новое</button>', $ru);
        $this->assertStringContainsString('Колір: Blue (ru)', $ru, 'the name is the variant\'s in the page language');
    }

    public function test_several_variants_are_a_choice_each_with_its_own_price_and_only_those_in_stock(): void
    {
        $this->shelf('bn-bag', [[100, 7000, 'Розмір: L'], [0, 7000, 'Розмір: S'], [100, 7500, 'Розмір: M'], [null, 7000, 'Розмір: XS']]);

        $page = $this->buyForm($this->get($this->at('/product/bn-bag/'))->assertOk()->getContent());

        $this->assertSame(2, substr_count($page, 'type="radio" name="variant"'));
        $this->assertStringContainsString('value="'.$this->newId('bn-bag', 0).'" required checked', $page);
        $this->assertStringContainsString('value="'.$this->newId('bn-bag', 2).'" required>', $page);
        $this->assertStringContainsString('Розмір: L: 7 000 грн</span>', $page, 'the name and its own price are printed');
        $this->assertStringContainsString('7 500', $page);
        $this->assertStringNotContainsString('Розмір: S<', $page, 'a zero is not offered');
        $this->assertStringNotContainsString('Розмір: XS', $page, 'NULL is not an offer of a new one');
        $this->assertStringNotContainsString('>100<', $page);
    }

    public function test_the_button_stands_exactly_where_a_new_variant_has_something_left(): void
    {
        $this->shelf('bn-zero', [[0, 9000, null]]);
        $this->shelf('bn-null', [[null, 9000, null]]);
        $this->shelf('bn-full', [[3, 9000, null]]);
        $this->shelf('bn-unpriced', [[3, 9000, null]]);
        CatalogueProductVariant::query()->whereHas('product', fn ($q) => $q->where('slug', 'bn-unpriced'))->where('condition', 'new')->update(['price' => null]);
        $this->shelf('bn-away', [[3, 9000, null]]);
        CatalogueProductVariant::query()->whereHas('product', fn ($q) => $q->where('slug', 'bn-away'))->where('condition', 'new')->update(['is_available' => false]);

        foreach (['bn-zero', 'bn-null', 'bn-unpriced', 'bn-away'] as $slug) {
            $this->assertStringNotContainsString('buy-new', $this->get($this->at("/product/{$slug}/"))->assertOk()->getContent(), $slug);
        }
        $this->assertStringContainsString('class="buy-new"', $this->get($this->at('/product/bn-full/'))->getContent());
    }

    public function test_what_a_buyer_took_is_no_longer_offered_and_a_finished_order_gives_it_back(): void
    {
        $this->shelf('bn-last', [[1, 9000, null]]);
        $this->buyNew($this->newId('bn-last'));
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $this->flushSession();

        $this->assertStringNotContainsString('buy-new', $this->get($this->at('/product/bn-last/'))->getContent(), 'the last unit is sold');

        Order::query()->update(['status' => 'returned']);
        $this->assertStringContainsString('class="buy-new"', $this->get($this->at('/product/bn-last/'))->getContent());
    }

    public function test_a_new_variant_cheaper_than_the_used_one_is_not_offered_and_that_is_one_rule(): void
    {
        // 10 products had it on 2026-10-26, 6 of them with a stock: SkyLine 2 Lite 931 against 8 600 is the extreme.
        $this->shelf('bn-cheap', [[5, 931, 'Колір: Green'], [5, 8600, 'Колір: Red'], [5, 9900, 'Колір: Blue']], used: 8600);
        $this->shelf('bn-cheap-one', [[5, 931, null]], used: 8600);

        $page = $this->buyForm($this->get($this->at('/product/bn-cheap/'))->getContent());
        $this->assertStringNotContainsString('Колір: Green', $page, 'cheaper than the used one: held back');
        $this->assertStringContainsString('Колір: Red', $page, 'equal to the used one is not cheaper');
        $this->assertStringContainsString('Колір: Blue', $page);
        $this->assertStringNotContainsString('buy-new', $this->get($this->at('/product/bn-cheap-one/'))->getContent());

        // by every door: the cart refuses it with the new sentence ...
        $this->buyNew($this->newId('bn-cheap-one'))->assertStatus(303);
        $cart = $this->get($this->at('/cart/'))->getContent();
        $this->assertStringContainsString('cart__empty', $cart);
        $this->assertStringContainsString('Це нове зараз купити не можна', $cart);

        // ... and so does the order, which asks again under its lock.
        try {
            (new PlaceSiteRequest)(['name' => 'А', 'phone' => '+38 (050) 123-45-67'], [], $this->delivery(), null, null, [$this->newId('bn-cheap-one')]);
            $this->fail('sold below the used price');
        } catch (SaleRefused $e) {
            $this->assertTrue($e->isNewGoods);
        }
        $this->assertSame(0, Order::count());
    }

    public function test_a_product_with_no_used_variant_has_nothing_to_be_cheaper_than(): void
    {
        $this->shelf('bn-only-new', [[5, 931, null]], used: null);

        $this->assertStringContainsString('class="buy-new"', $this->get($this->at('/product/bn-only-new/'))->getContent());
    }

    public function test_the_offer_is_in_the_models_order_and_reads_the_sold_lines_once(): void
    {
        $this->shelf('bn-order', [[100, 7000, 'a'], [100, 7000, 'b'], [100, 7000, 'c']]);
        $product = \App\Modules\Rental\Models\CatalogueProduct::query()->where('slug', 'bn-order')->firstOrFail()->load('variants');
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = strtolower($q->sql);
        });

        $offers = NewForSale::offersOf($product);

        $this->assertSame([$this->newId('bn-order', 0), $this->newId('bn-order', 1), $this->newId('bn-order', 2)], $offers->pluck('id')->all());
        $this->assertCount(1, array_filter($queries, fn ($s) => str_contains($s, 'order_items')), 'one read of what is sold, not one per variant');
    }

    // ----- the cart and the order -----

    public function test_a_new_variant_goes_cart_to_order_at_its_own_price_with_the_age_of_the_stock_said(): void
    {
        $this->shelf('bn-tent', [[100, 9000, 'Колір: Blue'], [100, 9400, 'Колір: Red']]);
        $red = $this->newId('bn-tent', 1);

        $this->buyNew($red)->assertStatus(303)->assertRedirect($this->at('/cart/'));
        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('cart__sale-line', $cart);
        $this->assertStringContainsString('Товар bn-tent (Нове: Колір: Red)', $cart);
        $this->assertStringContainsString('9 400', $cart);
        $this->assertStringContainsString('Купівля нового', $cart);
        $this->assertStringNotContainsString('Б/у річ', $cart);
        $this->assertStringNotContainsString('>100<', $cart);

        $this->walk()->assertRedirect($this->at('/checkout/success/'));

        $order = Order::query()->latest('id')->firstOrFail();
        $item = OrderItem::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame(OrderItemKind::Sale, $item->kind);
        $this->assertSame($red, (int) $item->catalogue_product_variant_id);
        $this->assertSame(9400.0, (float) $item->unit_price);
        $this->assertSame(1.0, (float) $item->quantity);
        $this->assertSame(9400.0, (float) $order->total_amount);
        $this->assertSame('Товар bn-tent (Нове: Колір: Red)', $item->name_snapshot);
        $this->assertNull($item->rental_booking_id);
        $this->assertSame(0, DB::table('deposits')->where('order_id', $order->id)->count());

        $note = (string) $order->events()->where('type', 'comment')->whereNull('actor_id')->value('note');
        $this->assertStringContainsString('Купівля нового', $note);
        $this->assertStringContainsString('9400', $note);
        $this->assertStringContainsString('2026-09-19', $note, 'the age of the stock is said on the order');
        $this->assertStringContainsString('наявність підтверджує менеджер', $note);
        $this->assertStringNotContainsString('Одиницю з парку', $note, 'the used piece\'s sentence is not borrowed');
        $this->assertSame(100, CatalogueProductVariant::find($red)->stock, 'the stock is never decremented: what is left is derived');
    }

    public function test_used_and_new_in_one_cart_are_two_items_with_two_notes_and_the_used_one_is_as_before(): void
    {
        $this->shelf('bn-mix', [[5, 9000, 'Колір: Blue']], used: 4000);
        $this->post($this->at('/cart/buy/'), ['product' => 'bn-mix']);
        $this->buyNew($this->newId('bn-mix'));

        $cart = $this->get($this->at('/cart/'))->getContent();
        $this->assertSame(2, substr_count($cart, 'cart__sale-line'));
        $this->assertStringNotContainsString('Купівля б/у', $cart);

        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $order = Order::query()->latest('id')->firstOrFail();
        $this->assertSame(13000.0, (float) $order->total_amount);
        $this->assertSame(['Товар bn-mix (Б/У)', 'Товар bn-mix (Нове: Колір: Blue)'], OrderItem::query()->where('order_id', $order->id)->orderBy('id')->pluck('name_snapshot')->all());
        $notes = $order->events()->where('type', 'comment')->orderBy('id')->pluck('note')->all();
        $this->assertCount(2, $notes);
        $this->assertStringContainsString('Купівля б/у', $notes[0]);
        $this->assertStringContainsString('Одиницю з парку це замовлення не знімає', $notes[0]);
        $this->assertStringContainsString('Купівля нового', $notes[1]);
    }

    public function test_a_new_variant_can_be_taken_out_of_the_cart(): void
    {
        $this->shelf('bn-tent', [[5, 9000, null]]);
        $this->buyNew($this->newId('bn-tent'));
        $this->get($this->at('/cart/'));
        $this->post($this->at('/cart/unbuy/'), ['piece' => $this->newId('bn-tent'), '_token' => session()->token()])->assertStatus(303);

        $this->assertStringContainsString('cart__empty', $this->get($this->at('/cart/'))->getContent());
    }

    public function test_only_a_new_variant_on_offer_can_be_put_in_by_this_door(): void
    {
        $this->shelf('bn-gone', [[0, 9000, null]]);
        $this->shelf('bn-hidden', [[5, 9000, null]]);
        \App\Modules\Rental\Models\CatalogueProduct::query()->where('slug', 'bn-hidden')->update(['is_published' => false]);
        $this->shelf('bn-used', [[5, 9000, null]]);
        $used = (int) CatalogueProductVariant::query()->whereHas('product', fn ($q) => $q->where('slug', 'bn-used'))->where('condition', 'used')->value('id');

        foreach ([$this->newId('bn-gone'), $this->newId('bn-hidden'), $used, 999999, 'abc', '', '-1', '1; drop'] as $variant) {
            $this->buyNew($variant)->assertStatus(303);
            $cart = $this->get($this->at('/cart/'))->getContent();
            $this->assertStringContainsString('cart__empty', $cart, (string) $variant);
            $this->assertStringContainsString('Це нове зараз купити не можна', $cart, (string) $variant);
        }
        $this->post($this->at('/cart/buy-new/'), [])->assertStatus(303);
    }

    public function test_the_same_variant_twice_is_one_line(): void
    {
        $this->shelf('bn-tent', [[5, 9000, null]]);
        $this->buyNew($this->newId('bn-tent'));
        $this->buyNew($this->newId('bn-tent'));

        $this->assertSame(1, substr_count($this->get($this->at('/cart/'))->getContent(), 'cart__sale-line'));
    }

    // ----- when it runs out -----

    public function test_a_line_whose_stock_was_taken_after_it_was_added_is_not_shown_and_not_ordered(): void
    {
        $this->shelf('bn-last', [[1, 9000, null]]);
        $this->buyNew($this->newId('bn-last'));
        $this->takeTheStock($this->newId('bn-last'));

        $this->assertStringContainsString('cart__empty', $this->get($this->at('/cart/'))->getContent());
    }

    /** The competing buyer commits while this request waits for the lock: seen through the statement that takes it. */
    public function test_a_new_variant_that_ran_out_inside_the_order_says_its_own_sentence_and_leaves_no_order(): void
    {
        $this->shelf('bn-last', [[1, 9000, null]]);
        $id = $this->newId('bn-last');
        $this->buyNew($id);
        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->get($this->at('/checkout/confirm/'))->assertOk();

        // Outside the order's transaction (it would take the competitor's order down with it): after the cart has read, for
        // the second time (the step's own guard is the first), that one unit is left - and before the order asks for it under the lock.
        $reads = 0;
        DB::listen(function ($q) use (&$reads, $id) {
            if (str_contains($q->sql, 'order_items') && ! str_contains(strtolower($q->sql), 'for update') && ++$reads === 2) {
                $this->takeTheStock($id);
            }
        });
        $before = Order::count();

        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/cart/'));

        $this->assertSame($before + 1, Order::count(), 'only the competing buyer\'s order exists');
        $page = $this->get($this->at('/cart/'))->getContent();
        $this->assertStringContainsString('Це нове зараз купити не можна', $page);
        $this->assertStringNotContainsString('Цю річ уже замовив', $page, 'not the used piece\'s sentence');
        $this->assertStringContainsString('cart__empty', $page);
    }

    public function test_the_used_piece_taken_says_the_used_sentence_still(): void
    {
        $this->shelf('bn-mix', [[5, 9000, null]], used: 4000);
        $this->post($this->at('/cart/buy/'), ['product' => 'bn-mix']);
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $this->flushSession();

        $this->post($this->at('/cart/buy/'), ['product' => 'bn-mix']);
        $page = $this->get($this->at('/cart/'))->getContent();
        $this->assertStringContainsString('Цю річ уже замовив', $page);
        $this->assertStringNotContainsString('Це нове зараз купити не можна', $page);
    }

    /** A sale line of the whole stock on somebody else's open order. */
    private function takeTheStock(int $variantId): void
    {
        static $inside = false;
        if ($inside) {
            return;
        }
        $inside = true;
        try {
            $variant = CatalogueProductVariant::findOrFail($variantId);
            $client = \App\Modules\Customers\Models\Client::create(['name' => 'Інший', 'source_site' => 'prokat']);
            $order = Order::create([
                'site' => 'prokat', 'customer_id' => $client->id, 'status' => 'request', 'channel' => 'site',
                'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
            ]);
            OrderItem::create([
                'order_id' => $order->id, 'catalogue_product_id' => $variant->catalogue_product_id, 'catalogue_product_variant_id' => $variantId,
                'kind' => OrderItemKind::Sale, 'name_snapshot' => 'x', 'unit_price' => 9000, 'quantity' => (int) $variant->stock, 'total_price' => 9000,
            ]);
        } finally {
            $inside = false;
        }
    }
}
