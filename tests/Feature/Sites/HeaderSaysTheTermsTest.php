<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-549: what the header says on every page of the storefront beyond the menu and the mark - the three lines of the
 * terms (from the shop settings, in two languages), the cart's count and sum, and WhatsApp beside Viber and Telegram.
 * Every request is a real HTTP request through the router and its middleware; the cart is built by the buyer's own
 * posts and the cookie is carried like a browser carries it (ADR 0037), not by `actingAs` or a session written by hand.
 * P-626: the cart wears the owner's SOLAR theme from this card on, as the home (P-619), the category
 * (P-620) and the product (P-623) already do. What is asked here is the STOREFRONT's frame, so the page
 * read is one that still wears it - `/favourites/`, which needs no fixture. NOT the sign-in page:
 * it is rate-limited (five a minute, P-? `customer-account`), and twenty guards knocking on it turned
 * the whole browser suite red with 429s. The frame is leaving the
 * site page by page; when the last one goes, these claims go with it rather than being pointed somewhere
 * else again.
 */
class HeaderSaysTheTermsTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** the first line is the location's town in the words of the checkout step (P-390); the other two are the settings' */
    private const UK = ['м. Буча (самовивіз за домовленністю)', 'Доставка Новою Поштою', 'Оплата тільки за дні прокату'];

    private const RU = ['г. Буча (самовывоз по договоренности)', 'Доставка Новой Почтой', 'Оплата только за дни проката'];

    protected function setUp(): void
    {
        parent::setUp();

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);

        // The cookie of the cart has to reach the next request, as in a browser: the session is the database's.
        config(['session.driver' => 'database']);
        foreach (['hdr-tent' => 100, 'hdr-bag' => 40] as $slug => $step) {
            $product = $this->product($slug);
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 30, 'tier_count' => 3]);
            foreach ([1, 2, 3] as $day) {
                $tariff->tiers()->create(['day' => $day, 'price' => $step * $day]);
            }
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '1000', 'is_available' => true, 'sort' => 0]);
        }
    }

    private function carry(TestResponse $response): TestResponse
    {
        foreach ($response->headers->getCookies() as $cookie) {
            $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        }

        return $response;
    }

    private function header(string $path): string
    {
        $response = $this->get($this->at($path));
        $this->assertContains($response->getStatusCode(), [200, 404], $path);
        preg_match('~<header>.*?</header>~s', $response->getContent(), $m);

        return $m[0] ?? '';
    }

    /** @return list<string> the lines of the list of terms, in order */
    private function termsIn(string $header): array
    {
        if (! preg_match('~<ul class="shop-terms">(.*?)</ul>~s', $header, $list)) {
            return [];
        }
        preg_match_all('~<li>(.*?)</li>~s', $list[1], $items);

        return array_map(fn (string $item) => html_entity_decode(trim($item)), $items[1]);
    }

    private function cartLink(string $header): string
    {
        // P-593 put the two sentences the script writes on this link as attributes, so the open tag is no longer
        // just the address: the text is read from after the tag, whatever the tag carries.
        preg_match('~<a href="/(?:ru/)?cart/"[^>]*>(.*?)</a>~s', $header, $m);

        return html_entity_decode($m[1] ?? '');
    }

    private function fillCart(): void
    {
        $this->carry($this->get($this->at('/favourites/')));
        $this->carry($this->post($this->at('/cart/add/'), ['product' => 'hdr-tent', 'from' => '2031-07-15', 'to' => '2031-07-16', 'quantity' => 1]))->assertRedirect();
        $this->carry($this->post($this->at('/cart/add/'), ['product' => 'hdr-bag', 'from' => '2031-07-15', 'to' => '2031-07-16', 'quantity' => 2]))->assertRedirect();
    }

    public function test_the_three_lines_stand_in_the_header_of_different_pages_in_each_language(): void
    {
        // P-619: the home page is the owner's SOLAR theme now; its own header prints the same three lines, and
        // `HomePageTest` asks for them there. Every page that still wears the header of P-613 is asked here.
        // P-623: `/product/…` is gone from this list for the same reason the home page went in P-619 - the
        // product page wears the owner's SOLAR theme from P-623, whose header is a different object with
        // guards of its own. What is asked here is the header of P-613, on every page that still wears it.
        foreach (['/favourites/', '/favourites/', '/no-such-page-anywhere/'] as $path) {
            $this->assertSame(self::UK, $this->termsIn($this->header($path)), "uk, {$path}");
            $this->assertSame(self::RU, $this->termsIn($this->header('/ru'.$path)), "ru, {$path}");
        }
    }

    public function test_two_lines_are_the_settings_and_follow_a_change(): void
    {
        $this->assertSame(self::UK, $this->termsIn($this->header('/favourites/')));

        RentalShopSetting::fetch()->setTermIn('uk', 'terms_delivery', 'Доставка кур’єром');
        $this->assertSame([self::UK[0], 'Доставка кур’єром', self::UK[2]], $this->termsIn($this->header('/favourites/')));
        $this->assertSame(self::RU, $this->termsIn($this->header('/ru/favourites/')), 'the other language did not move');

        RentalShopSetting::fetch()->setTermIn('ru', 'terms_payment', 'Оплата по факту');
        $this->assertSame([self::RU[0], self::RU[1], 'Оплата по факту'], $this->termsIn($this->header('/ru/favourites/')));
    }

    public function test_the_pickup_line_is_the_locations_town_not_a_second_copy_of_it(): void
    {
        Location::where('code', 'shop')->update(['address' => 'Ірпінь']);

        $this->assertSame(['м. Ірпінь (самовивіз за домовленністю)', self::UK[1], self::UK[2]], $this->termsIn($this->header('/favourites/')));
        $this->assertSame(['г. Ірпінь (самовывоз по договоренности)', self::RU[1], self::RU[2]], $this->termsIn($this->header('/ru/favourites/')));
        $this->assertStringNotContainsString('Буча', $this->header('/favourites/').$this->header('/ru/favourites/'));

        // The switch the pickup sentences of the category pages already obey: off, and the site says nothing of pickup.
        config(['sites.landings.pickup' => false]);
        $this->assertSame([self::UK[1], self::UK[2]], $this->termsIn($this->header('/favourites/')));
        config(['sites.landings.pickup' => true]);

        Location::where('code', 'shop')->update(['address' => '']);
        $this->assertSame([self::UK[1], self::UK[2]], $this->termsIn($this->header('/favourites/')), 'no town, no pickup line');
    }

    public function test_an_empty_line_leaves_no_place_and_no_line_leaves_no_list(): void
    {
        RentalShopSetting::fetch()->setTermIn('uk', 'terms_delivery', '   ');
        $header = $this->header('/favourites/');
        $this->assertSame([self::UK[0], self::UK[2]], $this->termsIn($header));
        $this->assertStringNotContainsString('<li></li>', preg_replace('~\s+~', '', $header));

        RentalShopSetting::fetch()->setTermIn('uk', 'terms_payment', null);
        Location::where('code', 'shop')->delete();
        $header = $this->header('/favourites/');
        $this->assertSame([], $this->termsIn($header));
        $this->assertStringNotContainsString('shop-terms', $header, 'no lines, no empty list');
        $this->assertSame([self::RU[1], self::RU[2]], $this->termsIn($this->header('/ru/favourites/')), 'a locale is never filled from the other one');
    }

    public function test_the_cart_says_its_count_and_sum_beside_the_number_and_an_empty_one_says_nothing(): void
    {
        $this->assertSame('Кошик', $this->cartLink($this->header('/favourites/')), 'no cookie, no cart');

        $this->fillCart();

        // The numbers and the line ids come from the CART page - it is the page that holds them, whatever
        // theme it wears. What is read in the storefront's header is read on a page that still has one.
        $cartPage = $this->get($this->at('/cart/'))->assertOk()->getContent();
        preg_match('~class="cart__rent-total">([^<]*)~u', $cartPage, $rent);
        $sum = html_entity_decode($rent[1]);
        $this->assertSame('Кошик (2) на суму '.$sum, $this->cartLink($this->header('/favourites/')), 'a page with the cookie says what the cart page totals');
        $this->assertSame('Корзина (2) на сумму '.$sum, $this->cartLink($this->header('/ru/favourites/')));
        $this->assertMatchesRegularExpression('~^Кошик \(2\) на суму [1-9][\d ]* грн$~u', $this->cartLink($this->header('/favourites/')));

        // Emptied: the same buyer, the same cookie - the bare word again.
        preg_match_all('~name="line" value="([a-z0-9]+)"~', $cartPage, $ids);
        $lines = array_values(array_unique($ids[1]));
        $this->assertCount(2, $lines);
        foreach ($lines as $id) {
            $this->carry($this->post($this->at('/cart/remove/'), ['line' => $id]));
        }
        $this->assertSame('Кошик', $this->cartLink($this->header('/favourites/')));
    }

    public function test_whatsapp_stands_beside_viber_and_telegram_on_the_same_number(): void
    {
        preg_match('~<nav aria-label="contacts">(.*?)</nav>~s', $this->header('/favourites/'), $nav);
        $number = ltrim(config('sites.contacts.viber'), '+');

        // P-613: the three are SIGNS now, so the name is in `aria-label` and not between the tags. That is what a
        // screen reader reads, so it is what this test reads too - and an empty link with no label would fail here.
        preg_match_all('~<a class="contact-way[^"]*" href="([^"]+)"[^>]*aria-label="(Viber|Telegram|WhatsApp)"~', $nav[1], $links, PREG_SET_ORDER);
        $this->assertSame(['Viber', 'Telegram', 'WhatsApp'], array_column($links, 2), 'the three, in this order');
        $byName = array_column($links, 1, 2);
        $this->assertSame('viber://chat?number=+'.$number, $byName['Viber']);
        $this->assertSame('https://wa.me/'.$number, $byName['WhatsApp'], 'the very number the Viber link has');
    }

    /**
     * Measured 2026-10-29 on the home page: 12 queries without a cookie; with a two-line cart 20 - the products with their
     * five relations (6), and one read of the tariff tiers per line (the cart page's own way of pricing a line, not copied).
     */
    public function test_a_visitor_without_a_cookie_costs_the_cart_nothing_and_the_cart_costs_the_same_however_many_lines(): void
    {
        DB::enableQueryLog();
        $without = $this->get($this->at('/'))->assertOk();
        $this->assertSame([], $without->headers->getCookies(), 'the catalogue page still sets no cookie');
        $bare = count(DB::getQueryLog());
        $this->assertSame(0, collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'sessions'))->count(), 'no cookie: no session is read or written (ADR 0037)');

        $this->fillCart();
        DB::flushQueryLog();
        $this->get($this->at('/'))->assertOk();
        $two = count(DB::getQueryLog());

        $this->carry($this->post($this->at('/cart/add/'), ['product' => 'hdr-tent', 'from' => '2031-07-22', 'to' => '2031-07-24', 'quantity' => 1]));
        DB::flushQueryLog();
        $this->get($this->at('/'))->assertOk();
        $three = count(DB::getQueryLog());

        $this->assertGreaterThan($bare, $two);
        $this->assertLessThanOrEqual($two + 2, $three, 'a line costs a query or two (the cart page itself builds its lines the same way), never a pile');
    }
}
