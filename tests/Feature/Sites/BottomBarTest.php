<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\GuestLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-589: the sticky bar at the bottom of every storefront page - Вибране, Порівняння, Переглянуті, Кошик.
 *
 * Two claims are held here, and they are the two the card makes.
 *
 * The first: the bar's cart says what the HEADER's cart says, because both read {@see CartSummary} and neither
 * counts anything itself. A second reading would be a second number, and the day they disagreed the visitor would
 * believe the nearer one.
 *
 * The second: the three lists are a cookie a SCRIPT wrote, and the server can read it. That is not free - Laravel
 * encrypts cookies, and `EncryptCookies` runs on a catalogue page as soon as the visitor carries a session cookie
 * (StartSessionWhereCookieIs), so without the exception in `bootstrap/app.php` the counters would be right for a
 * visitor with no session and zero for the same visitor a minute later. The last test here asks exactly that.
 *
 * That the bar is on EVERY page follows from where it is - the layout - and the list of views is walked from disk
 * by `ShopContactsInTheHeaderTest`, which would see a view that stopped extending it.
 * P-626: the cart wears the owner's SOLAR theme from this card on, as the home (P-619), the category
 * (P-620) and the product (P-623) already do. What is asked here is the STOREFRONT's frame, so the page
 * read is one that still wears it - `/favourites/`, which needs no fixture. NOT the sign-in page:
 * it is rate-limited (five a minute, P-? `customer-account`), and twenty guards knocking on it turned
 * the whole browser suite red with 429s. The frame is leaving the
 * site page by page; when the last one goes, these claims go with it rather than being pointed somewhere
 * else again.
 */
class BottomBarTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** @return array{count: ?string, sum: ?string} what the bar's cart cell prints */
    private function cartCell(string $html): array
    {
        preg_match('~<li data-bar-node="cart">.*?</li>~s', $html, $cell);
        preg_match('~<span class="bottom-bar__count" data-bar-count[^>]*>(\d+)</span>~', $cell[0] ?? '', $count);
        preg_match('~<span class="bottom-bar__sum" data-bar-sum>([^<]*)</span>~', $cell[0] ?? '', $sum);

        return ['count' => $count[1] ?? null, 'sum' => $sum[1] ?? null];
    }

    private function listCount(string $html, string $node): ?string
    {
        preg_match('~<li data-bar-node="'.$node.'">.*?data-bar-count[^>]*>(\d+)<~s', $html, $m);

        return $m[1] ?? null;
    }

    private function rentable(string $slug, int $next, string $deposit): void
    {
        $product = $this->product($slug);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => $next, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $deposit, 'is_available' => true, 'sort' => 0]);
    }

    public function test_the_bar_stands_at_the_bottom_with_its_four_nodes_in_order(): void
    {
        $html = $this->get($this->at('/no-such-page/'))->assertNotFound()->getContent();

        $this->assertStringContainsString('<nav class="bottom-bar" aria-label="Списки й кошик" data-bottom-bar', $html);
        preg_match_all('~<li data-bar-node="([a-z]+)">~', $html, $nodes);
        $this->assertSame(['favourites', 'compare', 'viewed', 'cart'], $nodes[1], 'the four cells, in the order legacy has them');

        // The three lists lead to their own pages, the cart to the cart; each is a plain link, so the bar works
        // with no script at all.
        foreach (['/favourites/', '/compare/', '/viewed/', '/cart/'] as $path) {
            $this->assertStringContainsString('href="'.$path.'" rel="nofollow"', $html);
        }
        // And in Russian the same four, under the language's own prefix.
        $russian = $this->get($this->at('/ru/no-such-page/'))->assertNotFound()->getContent();
        $this->assertStringContainsString('href="/ru/favourites/" rel="nofollow"', $russian);
        $this->assertStringContainsString('aria-label="Списки и корзина"', $russian);
    }

    public function test_the_cart_cell_says_exactly_what_the_header_says(): void
    {
        $this->rentable('bar-tent', 90, '12182');
        $this->rentable('bar-bag', 35, '4000');
        $this->post($this->at('/cart/add/'), ['product' => 'bar-tent', 'from' => '2031-07-12', 'to' => '2031-07-15', 'quantity' => 1])->assertRedirect();
        $this->post($this->at('/cart/add/'), ['product' => 'bar-bag', 'from' => '2031-07-12', 'to' => '2031-07-15', 'quantity' => 1])->assertRedirect();

        // P-626: the cart's figures live in the SESSION, and a catalogue page has none (ADR 0037, P-433) -
        // `/favourites/` would print the bare word whatever is in the cart. The sign-in page is in the
        // cart's own group, so it has the session, and it still wears the storefront's header.
        $html = $this->get($this->at('/account/login/'))->assertOk()->getContent();

        // What the header prints, taken from the page itself and not worked out here.
        preg_match('~<nav aria-label="menu">.*?Кошик \((\d+)\) на суму ([^<]+)</a>~s', $html, $header);
        $this->assertNotEmpty($header, 'the header prints the summary of P-549');

        $this->assertSame(['count' => $header[1], 'sum' => trim($header[2])], $this->cartCell($html), 'one source, one number');
        $this->assertSame('2', $this->cartCell($html)['count']);
    }

    public function test_an_empty_cart_is_a_zero_and_no_sum(): void
    {
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();

        $this->assertSame(['count' => '0', 'sum' => ''], $this->cartCell($html));
    }

    public function test_each_list_cell_counts_the_ids_of_its_own_cookie(): void
    {
        $html = $this->withUnencryptedCookie(GuestLists::FAVOURITES, '7,8,9')
            ->withUnencryptedCookie(GuestLists::VIEWED, '3')
            ->get($this->at('/no-such-page/'))->assertNotFound()->getContent();

        $this->assertSame('3', $this->listCount($html, 'favourites'));
        $this->assertSame('1', $this->listCount($html, 'viewed'));
        $this->assertSame('0', $this->listCount($html, 'compare'), 'no cookie is a zero, not a blank');
        // The number a reader hears is the number on the screen, in his own language.
        $this->assertStringContainsString('aria-label="3 у списку"', $html);
    }

    /**
     * The value comes from the visitor's browser, so it is read strictly: the newest first, each id once, digits
     * only, and never more than the ceiling legacy itself keeps (100).
     */
    public function test_the_reader_takes_ids_newest_first_once_each_and_no_more_than_the_ceiling(): void
    {
        $request = Request::create('/', 'GET', [], [GuestLists::VIEWED => '5,3,5,notanid,0,007, 9 ,-2,12']);

        $this->assertSame([5, 3, 9, 12], GuestLists::ids(GuestLists::VIEWED, $request));

        $many = Request::create('/', 'GET', [], [GuestLists::VIEWED => implode(',', range(1, 150))]);
        $this->assertCount(GuestLists::LIMIT, GuestLists::ids(GuestLists::VIEWED, $many));
        $this->assertSame(range(1, GuestLists::LIMIT), GuestLists::ids(GuestLists::VIEWED, $many), 'the oldest tail is dropped, not the head');

        // A value no browser would send is a zero, not a guess at what it meant.
        $huge = Request::create('/', 'GET', [], [GuestLists::VIEWED => str_repeat('1,', 4096)]);
        $this->assertSame([], GuestLists::ids(GuestLists::VIEWED, $huge));
        $this->assertSame(0, GuestLists::count(GuestLists::VIEWED, Request::create('/', 'GET', [], [GuestLists::VIEWED => ''])));
    }

    /**
     * The one that pays for the exception in `bootstrap/app.php`: on a page that carries the cookie layer
     * (the cart's own group, and any page once the visitor has a session cookie) a plain cookie written by a
     * script must still be readable. Without the exception EncryptCookies hands the page a null and the cell
     * silently says 0.
     */
    public function test_a_script_written_cookie_is_read_where_the_cookie_layer_runs(): void
    {
        $html = $this->withUnencryptedCookie(GuestLists::COMPARE, '4,5')
            ->get($this->at('/favourites/'))->assertOk()->getContent();

        $this->assertSame('2', $this->listCount($html, 'compare'), 'EncryptCookies leaves the three guest lists alone');
        $this->assertContains(GuestLists::COMPARE, GuestLists::COOKIES);
    }
}
