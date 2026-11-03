<?php

namespace Tests\Feature\Sites;

use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\DeliveryCorrection;
use App\Modules\Orders\Actions\PlaceSiteRequest;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderItemVariantRole;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Sale\NewForSale;
use App\Modules\Orders\Sale\SaleRefused;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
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

    /** P-507: the ONE list of what can be bought. It holds every variant of the product - what cannot be bought is in it too, disabled. */
    private function buyForm(string $page): string
    {
        $this->assertSame(1, preg_match('~<form[^>]*class="sale-offers".*?</form>~s', $page, $m), 'the product page has the one purchase list');

        return $m[0];
    }

    /** P-507: the used piece of a shelf, which is bought by its own id now. */
    private function usedId(string $slug): int
    {
        return (int) CatalogueProductVariant::query()->whereHas('product', fn ($q) => $q->where('slug', $slug))->where('condition', 'used')->orderBy('sort')->orderBy('id')->firstOrFail()->id;
    }

    private function newId(string $slug, int $nth = 0): int
    {
        return (int) CatalogueProductVariant::query()->whereHas('product', fn ($q) => $q->where('slug', $slug))->where('condition', 'new')->orderBy('sort')->orderBy('id')->get()[$nth]->id;
    }

    private function buyNew(int|string $variant, string $prefix = '')
    {
        return $this->post($this->at($prefix.'/cart/buy/'), ['variant' => (string) $variant]);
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

        $this->assertMatchesRegularExpression('~<form[^>]*class="sale-offers"[^>]*method="post"[^>]*action="[^"]*/cart/buy/"~', $page);
        $this->assertStringContainsString('name="variant" value="'.$this->newId('bn-tent').'"', $page);
        $this->assertStringContainsString('Купити</button>', $page);
        $this->assertStringContainsString('9 000', $page);
        $this->assertStringContainsString('Колір: Blue', $page);
        $this->assertStringNotContainsString('7347', $page, 'the stock is a gate, not a figure for a page');
        // P-507: one variant is a row of the one list as any other - a radio that is already checked, not a special shape.
        $this->assertSame(2, substr_count($page, 'type="radio" name="variant"'), 'the used piece of the shelf and the one new variant - one list');

        $ru = $this->get($this->at('/ru/product/bn-tent/'))->assertOk()->getContent();
        $this->assertStringContainsString('/ru/cart/buy/', $ru);
        $this->assertStringContainsString('Купить</button>', $ru);
        $this->assertStringContainsString('Колір: Blue (ru)', $ru, 'the name is the variant\'s in the page language');
    }

    public function test_several_variants_are_a_choice_each_with_its_own_price_and_only_those_in_stock(): void
    {
        $this->shelf('bn-bag', [[100, 7000, 'Розмір: L'], [0, 7000, 'Розмір: S'], [100, 7500, 'Розмір: M'], [null, 7000, 'Розмір: XS']]);

        $page = $this->buyForm($this->get($this->at('/product/bn-bag/'))->assertOk()->getContent());

        $this->assertSame(3, substr_count($page, 'type="radio" name="variant"'), 'the used piece and the two new ones that can be bought; stock 0 and NULL are no rows (P-570)');
        $this->assertSame(0, substr_count($page, 'disabled'), 'so every row printed can be chosen');
        // P-507: the row checked by default is the first AVAILABLE one - here the shelf's used piece, which stands first.
        $this->assertStringContainsString('value="'.$this->usedId('bn-bag').'" required  checked', $page);
        $this->assertSame(1, substr_count($page, 'checked'), 'exactly one row is checked');
        $this->assertStringContainsString('value="'.$this->newId('bn-bag', 2).'" required', $page);
        $this->assertStringNotContainsString('value="'.$this->newId('bn-bag', 1).'"', $page, 'stock 0: not a row');
        $this->assertStringContainsString('<span class="sale-offers__name">Розмір: L</span>', $page, 'the name is printed');
        $this->assertStringContainsString('<span class="sale-offers__price">7 000 грн</span>', $page, 'and its own price beside it');
        $this->assertStringContainsString('7 500', $page);
        // P-570 (owner 31.10) took back P-507's «show what could be»: the zero and the NULL are no rows at all.
        $this->assertStringNotContainsString('Розмір: S', $page);
        $this->assertStringNotContainsString('Розмір: XS', $page);
        $this->assertSame(0, substr_count($page, 'is-off'));
        $this->assertSame(0, substr_count($page, 'Зараз купити не можна'));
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

        // P-570: every one of these shelves has a used piece for sale, so the one button is there - and the NEW row that
        // cannot be bought is not printed at all (before it stood disabled with a word).
        foreach (['bn-zero', 'bn-null', 'bn-unpriced', 'bn-away'] as $slug) {
            $page = $this->buyForm($this->get($this->at("/product/{$slug}/"))->assertOk()->getContent());
            $this->assertStringNotContainsString('value="'.$this->newId($slug).'"', $page, $slug.': the new row is no row');
            $this->assertStringContainsString('value="'.$this->usedId($slug).'"', $page, $slug.': the used piece still stands');
        }
        $full = $this->buyForm($this->get($this->at('/product/bn-full/'))->getContent());
        $this->assertStringContainsString('value="'.$this->newId('bn-full').'" required  ', $full, 'with something left it can be chosen');
        $this->assertStringContainsString('type="submit"', $full);
    }

    public function test_what_a_buyer_took_is_no_longer_offered_and_a_finished_order_gives_it_back(): void
    {
        $this->shelf('bn-last', [[1, 9000, null]]);
        $this->buyNew($this->newId('bn-last'));
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $this->flushSession();

        $sold = $this->buyForm($this->get($this->at('/product/bn-last/'))->getContent());
        $this->assertStringNotContainsString('value="'.$this->newId('bn-last').'"', $sold, 'the last unit is sold: the row goes (P-570)');

        Order::query()->update(['status' => 'returned']);
        $back = $this->buyForm($this->get($this->at('/product/bn-last/'))->getContent());
        $this->assertStringContainsString('value="'.$this->newId('bn-last').'" required  ', $back, 'returned, so it can be chosen again');
    }

    public function test_a_new_variant_cheaper_than_the_used_one_is_not_offered_and_that_is_one_rule(): void
    {
        // 10 products had it on 2026-10-26, 6 of them with a stock: SkyLine 2 Lite 931 against 8 600 is the extreme.
        $this->shelf('bn-cheap', [[5, 931, 'Колір: Green'], [5, 8600, 'Колір: Red'], [5, 9900, 'Колір: Blue']], used: 8600);
        $this->shelf('bn-cheap-one', [[5, 931, null]], used: 8600);

        $page = $this->buyForm($this->get($this->at('/product/bn-cheap/'))->getContent());
        // P-570: the row is not printed at all (P-507 showed the name without a number, disabled); the price is nowhere.
        $this->assertStringNotContainsString('Колір: Green', $page, 'the row is gone');
        $this->assertStringNotContainsString('931', $page, 'the price P-483 holds back is not printed, not even struck out');
        $this->assertStringNotContainsString('value="'.$this->newId('bn-cheap').'"', $page, 'cheaper than the used one: not a choice');
        $this->assertStringContainsString('Колір: Red', $page, 'equal to the used one is not cheaper');
        $this->assertStringContainsString('Колір: Blue', $page);
        $cheapOne = $this->buyForm($this->get($this->at('/product/bn-cheap-one/'))->getContent());
        $this->assertStringNotContainsString('value="'.$this->newId('bn-cheap-one').'"', $cheapOne);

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

        $this->assertStringContainsString('class="sale-offers"', $this->get($this->at('/product/bn-only-new/'))->getContent());
    }

    public function test_the_offer_is_in_the_models_order_and_reads_the_sold_lines_once(): void
    {
        $this->shelf('bn-order', [[100, 7000, 'a'], [100, 7000, 'b'], [100, 7000, 'c']]);
        $product = CatalogueProduct::query()->where('slug', 'bn-order')->firstOrFail()->load('variants');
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
        $this->assertSame(OrderItemVariantRole::Piece, $item->variant_role, 'P-542: a new variant SOLD is the thing itself, not a wish');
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
        $this->post($this->at('/cart/buy/'), ['variant' => (string) $this->usedId('bn-mix')]);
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
        CatalogueProduct::query()->where('slug', 'bn-hidden')->update(['is_published' => false]);
        $this->shelf('bn-used', [[5, 9000, null]]);
        $used = (int) CatalogueProductVariant::query()->whereHas('product', fn ($q) => $q->where('slug', 'bn-used'))->where('condition', 'used')->value('id');

        // P-507: ONE door, and the refusal is the refusal of the thing's own kind. A NEW variant with nothing left
        // is "this new one cannot be bought"; a USED piece nobody offers is the used sentence; an id that is of no
        // variant of this page at all is neither, and says the one thing we know.
        $this->buyNew($this->newId('bn-gone'))->assertStatus(303);
        $cart = $this->get($this->at('/cart/'))->getContent();
        $this->assertStringContainsString('cart__empty', $cart);
        $this->assertStringContainsString('Це нове зараз купити не можна', $cart, 'a new variant with nothing left');

        // An unpublished product has no page, so its variant is not a row of any list: that is the third refusal,
        // the one that used to say "check the dates and the quantity" (P-507, the owner's decision of 26.10).
        foreach ([$this->newId('bn-hidden'), 999999, 'abc', '', '-1', '1; drop'] as $variant) {
            $this->buyNew($variant)->assertStatus(303);
            $cart = $this->get($this->at('/cart/'))->getContent();
            $this->assertStringContainsString('cart__empty', $cart, (string) $variant);
            $this->assertStringContainsString('Такої речі тут немає', $cart, (string) $variant.': an id of nothing is not an id of a new thing');
            $this->assertStringNotContainsString('Перевірте дати', $cart, (string) $variant.': this request has no dates in it');
        }
        // And the same door buys a USED piece when one is free - that is the point of one door (P-507). The refusal
        // for a used piece somebody holds is its own test, in OneListOfWhatIsForSaleTest.
        $this->buyNew($used)->assertStatus(303);
        $this->assertStringNotContainsString('cart__empty', $this->get($this->at('/cart/'))->getContent(), 'the used piece went in by the same door');
        $this->post($this->at('/cart/buy/'), [])->assertStatus(303);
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
        $this->post($this->at('/cart/buy/'), ['variant' => (string) $this->usedId('bn-mix')]);
        $this->walk()->assertRedirect($this->at('/checkout/success/'));
        $this->flushSession();

        $this->post($this->at('/cart/buy/'), ['variant' => (string) $this->usedId('bn-mix')]);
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
            $client = Client::create(['name' => 'Інший', 'source_site' => 'prokat']);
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

    /**
     * P-614: a new thing is STOCK, so a visitor may want several of it; a used piece is one object in a shed.
     *
     * Everything here is the cart's own arithmetic and the order's reservation - what a browser adds is the
     * stepper, and that is measured next door in `MobileCartTest`.
     */
    public function test_a_new_thing_is_bought_by_the_quantity_and_a_used_piece_is_one(): void
    {
        $this->shelf('bn-many', [[4, 1000, null]], used: 700);
        $new = $this->newId('bn-many');
        $used = $this->usedId('bn-many');

        $this->buyNew($new)->assertStatus(303);
        $this->buyNew($used)->assertStatus(303);

        // Asking for the same NEW thing again is one more of it; the same used piece again is still one piece.
        $this->buyNew($new)->assertStatus(303);
        $this->buyNew($used)->assertStatus(303);
        $this->assertSame([$new => 2, $used => 1], session('prokat.sale'));

        $page = $this->get($this->at('/cart/'))->assertOk()->getContent();
        preg_match('~<table class="cart__sale">.*?</table>~s', $page, $table);
        // The new line carries a stepper with its ceiling; the used one carries the number 1 and no form.
        $this->assertMatchesRegularExpression('~data-cart-quantity[^>]*data-limit="4"~', $table[0], 'the new line has no stepper, or no ceiling on it');
        $this->assertSame(1, preg_match_all('~data-cart-quantity~', $table[0]), 'the used piece was given a stepper: there is one of it');
        $this->assertStringContainsString('2 000 грн', $table[0], 'the sum of the new line is not price times quantity');
        $this->assertStringContainsString('700 грн', $table[0]);
        // «Разом купівля» is the sum of the lines, not of the prices.
        $this->assertMatchesRegularExpression('~cart__sale-total[^>]*><strong>2 700 грн~', $page);
    }

    public function test_the_quantity_of_a_new_thing_never_goes_past_what_is_left(): void
    {
        $this->shelf('bn-cap', [[2, 1500, null]], used: null);
        $new = $this->newId('bn-cap');
        $this->buyNew($new)->assertStatus(303);

        // Asked for five of two: the server keeps two, because the page must never hold a number the order
        // would refuse. The ceiling is the stock's, not the stepper's - a hand-made request meets the same wall.
        $this->post($this->at('/cart/update/'), ['piece' => (string) $new, 'quantity' => '5'])->assertStatus(303);
        $this->assertSame([$new => 2], session('prokat.sale'));

        // And pressing «+» once more is answered with the same two, so the stepper cannot run ahead of the shop.
        $this->buyNew($new)->assertStatus(303);
        $this->assertSame([$new => 2], session('prokat.sale'));

        // A used piece has no quantity at all: the request is refused with the page's own sentence.
        $this->shelf('bn-one', [], used: 900);
        $used = $this->usedId('bn-one');
        $this->buyNew($used)->assertStatus(303);
        $this->post($this->at('/cart/update/'), ['piece' => (string) $used, 'quantity' => '3'])->assertStatus(303);
        $this->assertSame(1, session('prokat.sale')[$used], 'a used piece was given a quantity');
        $this->assertTrue(session('cart_quantity_invalid'), 'nothing was said about the refusal');
    }

    public function test_the_order_reserves_as_many_new_things_as_the_line_asks_for(): void
    {
        $this->shelf('bn-three', [[5, 1200, null]], used: null);
        $new = $this->newId('bn-three');
        $this->buyNew($new)->assertStatus(303);
        $this->post($this->at('/cart/update/'), ['piece' => (string) $new, 'quantity' => '3'])->assertStatus(303);

        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->get($this->at('/checkout/confirm/'))->assertOk();
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertStatus(303);

        $item = OrderItem::query()->where('kind', OrderItemKind::Sale)->where('catalogue_product_variant_id', $new)->sole();
        $this->assertSame(3, (int) $item->quantity, 'the order took one of what the line asked three of');
        $this->assertSame('1200.0000', (string) $item->unit_price);
        $this->assertSame('3600.0000', (string) $item->total_price, 'the sum of the line is not price times quantity');

        // And the stock is three lighter, so the next buyer is offered what is really left.
        $this->assertSame(2, NewForSale::availableOf(CatalogueProductVariant::query()->findOrFail($new)));
    }

    /** P-614: the stock fell under the quantity asked for - the number comes down and the cart says so, rather than failing. */
    public function test_a_quantity_the_stock_fell_under_is_brought_down_and_said_out_loud(): void
    {
        $this->shelf('bn-drop', [[5, 800, null]], used: null);
        $new = $this->newId('bn-drop');
        $this->buyNew($new)->assertStatus(303);
        $this->post($this->at('/cart/update/'), ['piece' => (string) $new, 'quantity' => '4'])->assertStatus(303);

        // Somebody else buys three of the five.
        CatalogueProductVariant::query()->whereKey($new)->update(['stock' => 2]);

        $page = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('Залишилось менше, ніж ви просили', $page, 'the number came down in silence');
        $this->assertMatchesRegularExpression('~data-cart-quantity[^>]*data-limit="2"~', $page);
        $this->assertStringContainsString('1 600 грн', $page, 'the sum is not of the quantity that is actually left');
        $this->assertMatchesRegularExpression('~cart__sale-total[^>]*><strong>1 600 грн~', $page);
    }
}
