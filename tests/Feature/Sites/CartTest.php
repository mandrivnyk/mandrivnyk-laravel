<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductRelation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Cart\CartStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-341: the rental cart. Every request is a real HTTP request through the router and its middleware.
 * That the page prints nothing of the park is the business of `AvailabilityStaysBehindTheBackendTest`
 * (it walks this page with a full cart); what is held here is what the cart does and does not do.
 */
class CartTest extends TestCase
{
    use CreatesRealOrder;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const TARIFFS = [
        'cart-tent' => ['next' => 90, 'deposit' => '12182', 'step' => 100],
        'cart-bag' => ['next' => 35, 'deposit' => '4000', 'step' => 40],
        'cart-stove' => ['next' => 20, 'deposit' => '1500', 'step' => 25],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TARIFFS as $slug => $t) {
            $product = $this->product($slug);
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => $t['next'], 'tier_count' => 14]);
            for ($day = 1; $day <= 14; $day++) {
                $tariff->tiers()->create(['day' => $day, 'price' => $t['step'] * $day - ($day > 2 ? $day * 3 : 0)]);
            }
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $t['deposit'], 'is_available' => true, 'sort' => 0]);
        }
    }

    private function add(string $slug, string $from, string $to, int|string $quantity = 1, string $prefix = ''): TestResponse
    {
        return $this->post($this->at($prefix.'/cart/add/'), ['product' => $slug, 'from' => $from, 'to' => $to, 'quantity' => $quantity]);
    }

    private function cart(string $prefix = ''): string
    {
        return $this->get($this->at($prefix.'/cart/'))->assertOk()->getContent();
    }

    /** @return list<int> the whole numbers in the cells with the class, in order */
    private function cells(string $html, string $class): array
    {
        // P-601: a cell may carry `data-label` after its class now (on a phone the head row is gone and each
        // value says what it is), so anything up to the closing `>` is allowed between the two.
        preg_match_all('~class="'.preg_quote($class, '~').'"[^>]*>(?:<strong>)?([^<]*)~u', $html, $m);

        return array_map(fn (string $cell) => (int) preg_replace('/\D/', '', $cell), $m[1]);
    }

    /**
     * P-493: the deposit is no longer a cell of every row - it is ONE number in the strip under the table, for
     * the whole cart. So what used to be «the sum of the rows» is now read from there, and the arithmetic it
     * proves (per-unit deposit times the quantity, P-464) is the same arithmetic.
     */
    private function stripDeposit(string $html): array
    {
        preg_match_all('~class="deposit__sum">([^<]*)~u', $html, $m);

        return array_map(fn (string $cell) => (int) preg_replace('/\D/', '', $cell), $m[1]);
    }

    private function lineIds(string $html): array
    {
        preg_match_all('~data-line="([a-z0-9]+)"~', $html, $m);

        return $m[1];
    }

    public function test_add_change_the_quantity_and_remove_are_real_requests_and_the_cart_survives_a_reload(): void
    {
        $this->assertCount(0, $this->lineIds($this->cart()), 'the cart starts empty');

        $this->add('cart-tent', '2031-03-04', '2031-03-07', 2)->assertStatus(303)->assertRedirect($this->at('/cart/'));
        $this->add('cart-bag', '2031-03-04', '2031-03-07', 1);
        $before = $this->lineIds($this->cart());
        $this->assertCount(2, $before);
        $this->assertSame($before, $this->lineIds($this->cart()), 'a reload gives the same lines');

        $this->post($this->at('/cart/update/'), ['line' => $before[0], 'quantity' => 5])->assertRedirect($this->at('/cart/'));
        $html = $this->cart();
        $this->assertStringContainsString('name="quantity" min="1" step="1" value="5"', $html);
        $this->assertCount(2, $this->lineIds($html));

        $this->post($this->at('/cart/remove/'), ['line' => $before[0]])->assertRedirect($this->at('/cart/'));
        $this->assertSame([$before[1]], $this->lineIds($this->cart()));
        $this->assertSame([$before[1]], $this->lineIds($this->cart('/ru')), 'the other language shows the same cart');
    }

    public function test_the_same_product_and_period_adds_to_its_line_and_another_period_is_another_line(): void
    {
        $this->add('cart-tent', '2031-03-04', '2031-03-07', 2);
        $this->add('cart-tent', '2031-03-04', '2031-03-07', 3);
        $this->add('cart-tent', '2031-03-10', '2031-03-12', 1);

        $html = $this->cart();
        $this->assertCount(2, $this->lineIds($html));
        $this->assertStringContainsString('value="5"', $html);
    }

    public function test_a_request_that_is_not_a_request_changes_nothing_and_says_so_in_one_sentence(): void
    {
        $this->add('cart-tent', '2031-03-04', '2031-03-07', 2);
        $before = $this->cart();

        foreach ([
            ['cart-tent', '2031-03-10', '2031-03-04', 1],
            ['cart-tent', 'x', '2031-03-04', 1],
            ['cart-tent', '2031-03-04', '2031-03-06', 0],
            ['cart-tent', '2031-03-04', '2031-03-06', 'many'],
            ['no-such-product', '2031-03-04', '2031-03-06', 1],
        ] as [$slug, $from, $to, $quantity]) {
            $this->add($slug, $from, $to, $quantity)->assertRedirect($this->at('/cart/'));
            $page = $this->get($this->at('/cart/'))->assertOk()->getContent();
            $this->assertStringContainsString('class="cart__invalid"', $page);
            $this->assertCount(1, $this->lineIds($page));
        }
        $this->post($this->at('/cart/update/'), ['line' => $this->lineIds($before)[0], 'quantity' => 0]);
        $this->assertStringContainsString('value="2"', $this->cart());
        $this->assertStringNotContainsString('class="cart__invalid"', $this->cart(), 'the message is shown once');
    }

    /**
     * P-509, the owner's decision of 26.10: the third and last branch of one untrue sentence. `update` carries
     * `line` and `quantity` and nothing else, so it says so - and `sites.cart.invalid` stays where the dates
     * are real fields of the request.
     */
    public function test_a_wrong_quantity_is_told_about_the_quantity_and_the_dates_keep_their_own_sentence(): void
    {
        $this->add('cart-tent', '2031-03-04', '2031-03-07', 2);
        $line = $this->lineIds($this->cart())[0];

        foreach ([0, -3, 'many'] as $quantity) {
            $this->post($this->at('/cart/update/'), ['line' => $line, 'quantity' => $quantity])->assertRedirect($this->at('/cart/'));
            $page = $this->cart();
            $this->assertStringContainsString('Перевірте кількість.', $page, (string) $quantity);
            $this->assertStringNotContainsString('Перевірте дати й кількість.', $page, (string) $quantity.': the request has no dates in it');
            $this->assertStringContainsString('value="2"', $page, 'and the quantity is still what it was');
        }

        $this->post($this->at('/ru/cart/update/'), ['line' => $line, 'quantity' => 0]);
        $this->assertStringContainsString('Проверьте количество.', $this->cart('/ru'));

        // The dates sentence is untouched where it is true: `add` carries dates, and a backwards period is its business.
        $this->add('cart-tent', '2031-03-10', '2031-03-04', 1);
        $page = $this->cart();
        $this->assertStringContainsString('Перевірте дати й кількість.', $page);
        $this->assertStringNotContainsString('Перевірте кількість.', $page);
    }

    public function test_an_unpublished_product_is_not_added(): void
    {
        $this->product('cart-hidden', published: false);

        $this->add('cart-hidden', '2031-03-04', '2031-03-06');

        $this->assertCount(0, $this->lineIds($this->cart()));
    }

    public function test_a_product_that_is_not_rented_out_is_not_added_and_the_rented_one_is(): void
    {
        $this->product('cart-gas')->update(['is_rentable' => false]);

        $this->add('cart-gas', '2031-03-04', '2031-03-06', 2)->assertRedirect($this->at('/cart/'));
        $page = $this->cart();
        $this->assertCount(0, $this->lineIds($page));
        $this->assertSame([], session(CartStore::KEY, []), 'nothing was even stored: the cart view hides rows, so the view alone would not tell');
        // P-482, the owner's decision of 26.10: the refusal says the cause it knows - the thing is not let out -
        // instead of "check the dates and the quantity", which were both right in that request.
        $this->assertStringContainsString('Цю річ напрокат не здають', $page);
        $this->assertStringNotContainsString('Перевірте дати', $page);

        $this->add('cart-tent', '2031-03-04', '2031-03-06', 2);
        $this->add('cart-bag', '2031-03-04', '2031-03-06', 1);
        $this->assertCount(2, $this->lineIds($this->cart()), 'P-482: a rented-out product still goes in');
    }

    public function test_the_refusal_for_a_thing_that_is_not_rented_out_is_its_own_sentence_in_both_languages(): void
    {
        $this->product('cart-gas')->update(['is_rentable' => false]);

        foreach (['' => 'Цю річ напрокат не здають', '/ru' => 'Эту вещь напрокат не сдают'] as $prefix => $sentence) {
            $this->add('cart-gas', '2031-03-04', '2031-03-06', 1, $prefix)->assertRedirect($this->at($prefix.'/cart/'));
            $page = $this->cart($prefix);
            $this->assertStringContainsString($sentence, $page, $prefix);
            $this->assertStringNotContainsString('cart__line', $page, $prefix);
        }

        // The other way round: a request whose dates really are wrong keeps the sentence about the dates.
        $this->add('cart-tent', '2031-03-10', '2031-03-04', 1);
        $this->assertStringContainsString('Перевірте дати й кількість', $this->cart());

        // And a slug that is no product keeps it too: there the cause IS the request, and nothing pretends to know more.
        $this->add('no-such-product', '2031-03-04', '2031-03-06', 1);
        $page = $this->cart();
        $this->assertStringContainsString('Перевірте дати й кількість', $page);
        $this->assertStringNotContainsString('напрокат не здають', $page);
    }

    public function test_a_line_whose_product_stopped_being_rented_out_is_not_shown(): void
    {
        $this->add('cart-tent', '2031-03-04', '2031-03-07', 2);
        $this->add('cart-bag', '2031-03-04', '2031-03-07', 1);
        $this->assertCount(2, $this->lineIds($this->cart()));

        CatalogueProduct::query()->where('slug', 'cart-bag')->update(['is_rentable' => false]);

        $this->assertCount(1, $this->lineIds($this->cart()), 'the line stays in the session store but is not shown');
    }

    public function test_the_quantity_has_no_ceiling(): void
    {
        foreach ([4417, 7731, 1000000] as $quantity) {
            $this->add('cart-bag', '2031-03-0'.($quantity === 4417 ? 4 : ($quantity === 7731 ? 5 : 6)), '2031-03-09', $quantity)->assertRedirect();
        }

        $html = $this->cart();
        $this->assertCount(3, $this->lineIds($html));
        $this->assertStringNotContainsString('cart__invalid', $html);
        $this->assertSame([(4417 + 7731 + 1000000) * 4000], $this->stripDeposit($html), 'a million of a thing is a million deposits');
    }

    public function test_the_rent_total_and_the_deposit_total_are_two_numbers_each_the_sum_of_its_rows(): void
    {
        $this->add('cart-tent', '2031-03-04', '2031-03-07', 2);
        $this->add('cart-bag', '2031-03-04', '2031-03-11', 3);
        $this->add('cart-stove', '2031-03-07', '2031-03-10', 1);

        foreach (['', '/ru'] as $prefix) {
            $html = $this->cart($prefix);
            $rent = $this->cells($html, 'cart__rent');
            $deposit = $this->stripDeposit($html);

            $this->assertCount(3, $rent);
            $this->assertSame(array_sum($rent), $this->cells($html, 'cart__rent-total')[0]);
            $this->assertSame([2 * 12182 + 3 * 4000 + 1500], $deposit, 'deposit is the per-unit deposit times the quantity, summed over the cart');
            $this->assertNotSame(array_sum($rent) + $deposit[0], $this->cells($html, 'cart__rent-total')[0], 'the two are never added');
            $this->assertCount(1, $this->cells($html, 'cart__rent-total'));
            $this->assertStringNotContainsString('cart__deposit', $html, 'P-493: the deposit is not a column and not a row of the totals');
        }
    }

    public function test_a_line_costs_what_the_calculator_says_on_three_lines(): void
    {
        // A plain stay, a long one (past the fourteenth day) and a Friday-to-Monday weekend.
        $cases = [['cart-tent', '2031-03-04', '2031-03-07', 2], ['cart-bag', '2031-03-04', '2031-03-24', 3], ['cart-stove', '2031-03-07', '2031-03-10', 4]];
        $answers = [];
        foreach ($cases as [$slug, $from, $to, $quantity]) {
            $answers[] = $this->postJson($this->at('/product/'.$slug.'/calculate/'), ['from' => $from, 'to' => $to, 'quantity' => $quantity])->assertOk()->json();
            $this->add($slug, $from, $to, $quantity);
        }

        $html = $this->cart();
        $this->assertSame(array_column($answers, 'total'), $this->cells($html, 'cart__rent'));
        $this->assertSame([array_sum(array_column($answers, 'deposit'))], $this->stripDeposit($html), 'P-464: the calculator deposit is already multiplied by the quantity, as the cart line is');
        $this->assertTrue($answers[2]['weekend']);
        $this->assertStringContainsString(__('sites.cart.weekend', [], 'uk'), $html);
        // P-618: the billed days stand beside the two dates, in the card's own strip («N днів»), not in a <dd>.
        preg_match_all('~<div class="mc-days"><b>(\d+) [^<]*</b>~u', $html, $days);
        $this->assertSame(array_column($answers, 'days'), array_map('intval', $days[1]));
    }

    public function test_the_line_shows_the_product_the_period_the_days_the_unit_price_and_the_deposit(): void
    {
        $this->add('cart-tent', '2031-03-04', '2031-03-07', 2);

        $html = $this->cart();
        $this->assertStringContainsString('Товар cart-tent', $html);
        // P-493: the period is two dates in the item's cell, each whole.
        $this->assertStringContainsString('04.03.2031', $html);
        $this->assertStringContainsString('07.03.2031', $html);
        $unit = $this->postJson($this->at('/product/cart-tent/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1])->json('unit_price');
        $this->assertStringContainsString(number_format($unit, 0, '', ' ').' грн', $html);
        $this->assertStringContainsString('24 364 грн', $html, '2 x 12182 deposit');
        $this->assertStringContainsString('Товар ru cart-tent', $this->cart('/ru'));
    }

    public function test_the_cart_page_is_noindex_and_an_empty_cart_is_a_page_not_a_refusal(): void
    {
        $html = $this->cart();

        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
        $this->assertStringContainsString('cart__empty', $html);
        $this->assertStringNotContainsString('cart__suggestions', $html);
        $this->assertStringContainsString('<h1>Кошик</h1>', $html);
        $this->assertStringContainsString('<h1>Корзина</h1>', $this->cart('/ru'));
    }

    public function test_the_session_exists_on_the_cart_routes_only(): void
    {
        foreach (['/', '/product/cart-tent/', '/ru/product/cart-tent/'] as $path) {
            $response = $this->get($this->at($path))->assertOk();
            $this->assertSame([], $response->headers->getCookies(), "{$path} must not set a cookie");
        }
        $this->assertNotSame([], $this->get($this->at('/cart/'))->headers->getCookies(), 'the cart is the page with a session');
    }

    public function test_the_product_page_carries_the_form_that_puts_the_calculator_into_the_cart(): void
    {
        $html = $this->get($this->at('/ru/product/cart-tent/'))->assertOk()->getContent();

        $this->assertStringContainsString('<form method="post" action="/ru/cart/add/" data-cart-add>', $html);
        $this->assertStringContainsString('name="product" value="cart-tent"', $html);
        $this->assertStringContainsString('/js/cart-add.js', $html);
        $this->assertStringNotContainsString('_token', $html, 'no token on a page without a session');
        $this->assertFileExists(public_path('js/cart-add.js'));
    }

    public function test_csrf_guards_the_two_forms_of_the_cart_page_and_leaves_the_add_and_the_calculator_alone(): void
    {
        // The framework skips the check under the `testing` environment; production does not.
        $this->app->detectEnvironment(fn () => 'production');

        $this->add('cart-tent', '2031-03-04', '2031-03-07')->assertStatus(303);
        $this->postJson($this->at('/product/cart-tent/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1])->assertOk();

        $line = $this->lineIds($this->cart())[0];
        $this->post($this->at('/cart/update/'), ['line' => $line, 'quantity' => 9])->assertStatus(419);
        $this->post($this->at('/cart/remove/'), ['line' => $line])->assertStatus(419);

        $token = $this->app['session.store']->token();
        $this->post($this->at('/cart/update/'), ['line' => $line, 'quantity' => 9, '_token' => $token])->assertStatus(303);
        $this->assertStringContainsString('value="9"', $this->cart());
    }

    public function test_the_suggestions_are_the_same_block_for_gear_that_is_busy_and_for_gear_that_is_free(): void
    {
        // Two products with the same suggestions; one of them is booked on exactly the dates of the cart.
        $busy = $this->product('cart-busy');
        $free = $this->product('cart-free');
        foreach ([$busy, $free] as $product) {
            RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 50, 'tier_count' => 14])->tiers()->create(['day' => 1, 'price' => 100]);
        }
        $busy->update(['tracks_units' => true]);
        $depot = Location::create(['code' => 'cart', 'name' => 'Cart', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $busy->id,
            'quantity' => 1, 'date_from' => '2031-05-10', 'date_to' => '2031-05-13',
            'billed_days' => 3, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 3,
            'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $depot->id, 'return_location_id' => $depot->id,
        ]);
        foreach ([$busy, $free] as $product) {
            foreach (['cart-tent' => 'cross', 'cart-bag' => 'up'] as $slug => $kind) {
                CatalogueProductRelation::create(['catalogue_product_id' => $product->id, 'related_product_id' => CatalogueProduct::where('slug', $slug)->value('id'), 'kind' => $kind]);
            }
        }

        $blocks = [];
        foreach (['cart-busy', 'cart-free'] as $slug) {
            $this->flushSession();
            $this->add($slug, '2031-05-10', '2031-05-13', 1);
            $html = $this->cart();
            preg_match('~<section class="related cart__suggestions">.*?</section>~s', $html, $block);
            $this->assertNotEmpty($block, "{$slug}: the block is there");
            $blocks[$slug] = $block[0];
        }

        $this->assertSame(2, substr_count($blocks['cart-busy'], '<li>'));
        $this->assertSame(2, substr_count($blocks['cart-free'], '<li>'));
        $this->assertSame($blocks['cart-free'], $blocks['cart-busy'], 'the same block, byte for byte');
    }

    public function test_a_product_already_in_the_cart_is_not_suggested_and_the_block_follows_the_links_not_the_park(): void
    {
        $tent = CatalogueProduct::where('slug', 'cart-tent')->first();
        $bag = CatalogueProduct::where('slug', 'cart-bag')->first();
        CatalogueProductRelation::create(['catalogue_product_id' => $tent->id, 'related_product_id' => $bag->id, 'kind' => 'cross']);

        $this->add('cart-tent', '2031-03-04', '2031-03-07');
        $this->assertStringContainsString('cart__suggestions', $this->cart());

        $this->add('cart-bag', '2031-03-04', '2031-03-07');
        $this->assertStringNotContainsString('cart__suggestions', $this->cart(), 'both are in the cart; nothing left to suggest');
    }

    /**
     * ADR 0010 in the cart's own code. The source guard of `AvailabilityStaysBehindTheBackendTest` scans the
     * whole Sites module; this one names the cart's files so that a moved file cannot slip out of both.
     */
    /**
     * P-604: the cart as a link. What the set has to carry is the least that rebuilds it - ids, dates,
     * quantities - and the test says BOTH halves of that: the same set comes back, and nothing about the
     * person who sent it ever went in.
     */
    public function test_a_shared_link_rebuilds_the_same_set_for_whoever_opens_it(): void
    {
        $this->add('cart-tent', '2031-03-04', '2031-03-07', 2);
        $this->add('cart-bag', '2031-03-11', '2031-03-14', 1);

        preg_match('~/cart/shared/([A-Za-z0-9_-]+)~', $this->cart(), $link);
        $this->assertNotEmpty($link, 'the cart does not print a link of its own set');
        $code = $link[1];

        // The link says ids, dates and numbers - and no word of the visitor.
        $said = (string) base64_decode(strtr($code, '-_', '+/'), true);
        $this->assertStringContainsString('2031-03-04', $said);
        $this->assertStringNotContainsString('@', $said);
        $this->assertSame(0, preg_match('~[\x{0400}-\x{04FF}]~u', $said), 'a name or a word of a person travelled in the link');
        $this->assertStringNotContainsString(session()->getId(), $said);

        // Another visitor, an empty cart: the set arrives whole and without a question.
        $this->flushSession();
        $this->get($this->at('/cart/shared/'.$code.'/'))->assertStatus(303)->assertRedirect($this->at('/cart/'));

        $html = $this->cart();
        $this->assertSame(2, substr_count($html, 'cart__line'), 'the set did not come back as two lines');
        $this->assertStringContainsString('04.03', $html);
        $this->assertStringContainsString('11.03', $html);
        preg_match_all('~name="quantity"[^>]*value="(\d+)"~', $html, $quantities);
        $this->assertSame([2, 1], array_map('intval', $quantities[1]), 'the quantities of the set did not survive the link');
    }

    /** P-604: a cart that already holds something is never emptied on sight - the page asks first. */
    public function test_a_shared_link_asks_before_it_touches_a_cart_that_is_not_empty(): void
    {
        $this->add('cart-tent', '2031-03-04', '2031-03-07', 1);
        preg_match('~/cart/shared/([A-Za-z0-9_-]+)~', $this->cart(), $link);

        $this->flushSession();
        $this->add('cart-stove', '2031-05-01', '2031-05-03', 1);

        $asked = $this->get($this->at('/cart/shared/'.$link[1].'/'))->assertOk();
        $asked->assertSee('Набір, яким з вами поділились')->assertSee('Додати до мого кошика')->assertSee('Замінити мій кошик');
        $this->assertSame(1, count((array) session('prokat.cart')), 'the link emptied a cart it was only asked about');

        // «Додати» keeps what was there; «замінити» would have left one line, and that is the other button.
        $this->post($this->at('/cart/shared/'), ['code' => $link[1], 'mode' => 'merge'])->assertStatus(303);
        $this->assertSame(2, count((array) session('prokat.cart')));

        $this->post($this->at('/cart/shared/'), ['code' => $link[1], 'mode' => 'replace'])->assertStatus(303);
        $this->assertSame(1, count((array) session('prokat.cart')), 'replacing left more than the shared set');
    }

    /** P-604: a link is older than the shop. What is gone from it is skipped, and nothing breaks. */
    public function test_a_shared_link_skips_what_the_shop_no_longer_lets_out(): void
    {
        $this->add('cart-tent', '2031-03-04', '2031-03-07', 1);
        $this->add('cart-bag', '2031-03-11', '2031-03-14', 1);
        preg_match('~/cart/shared/([A-Za-z0-9_-]+)~', $this->cart(), $link);

        CatalogueProduct::where('slug', 'cart-bag')->update(['is_rentable' => false]);

        $this->flushSession();
        $this->get($this->at('/cart/shared/'.$link[1].'/'))->assertStatus(303);
        $html = $this->cart();

        $this->assertSame(1, substr_count($html, 'cart__line'), 'the line of a thing that is no longer let out came back');
        $this->assertStringNotContainsString('Товар cart-bag', $html);

        // And a link that holds nothing we still rent says so ON the page, instead of filling nothing and
        // sending the visitor to a cart that looks untouched.
        CatalogueProduct::where('slug', 'cart-tent')->update(['is_rentable' => false]);
        $this->flushSession();
        $this->get($this->at('/cart/shared/'.$link[1].'/'))->assertOk()->assertSee('Набір, яким з вами поділились');
        $this->assertSame([], (array) session('prokat.cart'), 'a link of things we no longer let out put something in the cart');
    }

    public function test_the_carts_own_sources_never_reach_for_the_park(): void
    {
        $files = Finder::create()->files()->in(app_path('Modules/Sites/Cart'))->name('*.php')
            ->append([
                app_path('Modules/Sites/Http/Controllers/Prokat/CartController.php'),
                resource_path('views/sites/prokat/cart.blade.php'),
                resource_path('views/sites/prokat/partials/calculator.blade.php'),
                public_path('js/cart-add.js'),
                // P-601 and P-603 gave the cart two more scripts, and they are the cart's sources too:
                // the stepper and the ticks must no more reach for the park than the page they stand on.
                public_path('js/cart-quantity.js'),
                public_path('js/cart-select.js'),
                // P-604: the link that carries a set, and the page it opens.
                public_path('js/cart-share.js'),
                // P-612: the one place that writes the server's numbers into the page, and the removal that
                // uses it. They are the cart's sources as much as the stepper is.
                public_path('js/cart-numbers.js'),
                public_path('js/cart-remove.js'),
                resource_path('views/sites/prokat/cart-shared.blade.php'),
            ]);

        // P-614 narrows ONE word of this pattern, and only that one: the bare «stock» became «->stock» and the
        // two stock tables by name.
        //
        // The guard is about the PARK - ADR 0010, the storefront never says how many tents the shop owns. Goods
        // for SALE are a different thing and always were: P-483 gave a new variant a stock and the purchase half
        // has asked `NewForSale::availableOf()` since, which this pattern has never matched. What P-614 adds is a
        // quantity for those goods, and with it the word «stock» in the prose that explains why a thing to buy
        // has a ceiling and a thing to rent has none. Banning the word banned the explanation, not the reach.
        //
        // What stays banned is the reach itself: reading a stock column here (`->stock`) instead of asking the
        // purchase half's own authority, and every class and column of the park.
        $pattern = '~(BookingConflicts|OccupancyGrid|Occupancy|FleetUnit|UnitAvailability|LostDemand|RentalBooking|CatalogueVariantStock|CatalogueVariantSupplierStock|Rental\\\\(Availability|Fleet)\b|is_available|fleet_capacity|tracks_units|blocked_dates|->stock\b|catalogue_variant_stock|variant_stock|quantity_left|InStock|OutOfStock)~i';
        $scanned = [];
        foreach ($files as $file) {
            $scanned[] = $file->getFilename();
            $this->assertDoesNotMatchRegularExpression($pattern, $file->getContents(), "{$file->getPathname()} reaches for the park");
        }

        // P-593 added CartAnswer.php to this directory, and this list is the ledger that noticed it;
        // P-603 added CartSelection.php, and it noticed that too; P-627 added RemovedLines.php.
        $this->assertEqualsCanonicalizing(['CartAnswer.php', 'CartController.php', 'CartPage.php', 'CartSelection.php', 'CartStore.php', 'RemovedLines.php', 'SaleCartPage.php', 'CartSnapshot.php', 'CartSnapshotPage.php', 'SaleCartStore.php', 'cart-add.js', 'cart-numbers.js', 'cart-quantity.js', 'cart-remove.js', 'cart-select.js', 'cart-share.js', 'cart.blade.php', 'cart-shared.blade.php', 'calculator.blade.php'], $scanned);
    }

    /**
     * P-610: the purchase half no longer carries the hint under it.
     *
     * The owner asked for the paragraph to go, and it carried meaning - that a thing is bought without dates
     * and without a deposit, and that somebody will ring about paying and collecting. That meaning leaves the
     * screen with it; this test only holds that it is gone and that nothing is left calling for words that no
     * longer exist. The three keys went with the paragraph, because nothing else printed them.
     */
    public function test_the_purchase_half_carries_no_hint_under_it(): void
    {
        // A USED piece: the setUp's variants are the deposit's, `new` and with no stock, and a new one is
        // bought only where there is stock (P-483).
        $piece = CatalogueProductVariant::create([
            'catalogue_product_id' => CatalogueProduct::query()->where('slug', 'cart-bag')->firstOrFail()->id,
            'condition' => 'used', 'price' => 3000, 'is_available' => true, 'sort' => 1,
        ]);
        $this->post($this->at('/cart/buy/'), ['variant' => (string) $piece->id])->assertStatus(303);
        // P-614: the session holds variant id => quantity now, so the IDS are the keys.
        $this->assertSame([$piece->id], array_keys(session('prokat.sale', [])), 'the piece never went into the cart, so this proves nothing');

        foreach (['' => 'uk', '/ru' => 'ru'] as $prefix => $locale) {
            $page = $this->get($this->at($prefix.'/cart/'))->assertOk()->getContent();

            $this->assertStringNotContainsString('без дат і застави', $page, "{$locale}: the hint is still printed");
            $this->assertStringNotContainsString('без дат и залога', $page);
            // And the view is not asking for a key that is not there any more: an unresolved key prints itself.
            $this->assertStringNotContainsString('sites.cart.sale_note', $page, "{$locale}: the view still calls for the words");
            // The rest of the half stands: the heading, the price and the total.
            $this->assertStringContainsString('cart__sale-total', $page, "{$locale}: the purchase total went with the hint");
        }

        foreach (['uk', 'ru'] as $locale) {
            $words = require base_path("lang/{$locale}/sites.php");
            foreach (['sale_note', 'sale_note_new', 'sale_note_mixed'] as $key) {
                $this->assertArrayNotHasKey($key, $words['cart'], "{$locale}: {$key} is still in the language file with nothing printing it");
            }
        }
    }
}
