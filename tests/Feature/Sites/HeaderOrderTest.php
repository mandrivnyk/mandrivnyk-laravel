<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-554, owner 29.10: the header has no "Home" item (the mark is the same link) and the cart is the last thing in it.
 * The key `sites.menu.home` stays: the trail and the JSON-LD still name the home page (VisibleTrailTest, CatalogueJsonLdTest).
 * Real HTTP requests, the markup of the whole <header>.
 * P-626: the cart wears the owner's SOLAR theme from this card on, as the home (P-619), the category
 * (P-620) and the product (P-623) already do. What is asked here is the STOREFRONT's frame, so the page
 * read is one that still wears it - `/favourites/`, which needs no fixture. NOT the sign-in page:
 * it is rate-limited (five a minute, P-? `customer-account`), and twenty guards knocking on it turned
 * the whole browser suite red with 429s. The frame is leaving the
 * site page by page; when the last one goes, these claims go with it rather than being pointed somewhere
 * else again.
 */
class HeaderOrderTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $product = $this->product('ord-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 30, 'tier_count' => 1]);
        $tariff->tiers()->create(['day' => 1, 'price' => 100]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '1000', 'is_available' => true, 'sort' => 0]);
    }

    private function header(string $path): string
    {
        $response = $this->get($this->at($path));
        $this->assertContains($response->getStatusCode(), [200, 404], $path);
        $this->assertSame(1, preg_match('~<header>.*?</header>~s', $response->getContent(), $m), $path);

        return $m[0];
    }

    /** @return list<array{0: string, 1: string}> every link of the header in document order: [href, its inner html] */
    private function links(string $header): array
    {
        preg_match_all('~<a\s+href="([^"]*)"[^>]*>(.*?)</a>~s', $header, $m, PREG_SET_ORDER);

        return array_map(fn (array $a) => [$a[1], $a[2]], $m);
    }

    /**
     * P-619: not the home page. It wears the owner's SOLAR theme now, whose header has an order of its own -
     * his, from the design - and the order pinned here is P-554's, for the header every OTHER page wears.
     * That the solar header carries the shop's contacts, the way in and the cart at all is asked by
     * `ShopContactsInTheHeaderTest` and `AccountInTheHeaderTest`, which walk every view on disk.
     */
    // P-623: `/product/…` is gone from this list for the same reason the home page went in P-619 - the
    // product page wears the owner's SOLAR theme from P-623, whose header is a different object with
    // guards of its own. What is asked here is the header of P-613, on every page that still wears it.
    private const PAGES = ['/favourites/', '/no-such-page-anywhere/'];

    public function test_there_is_no_home_item_in_the_header_and_the_mark_is_the_only_way_home(): void
    {
        foreach (['uk' => [''], 'ru' => ['/ru']] as $lang => [$prefix]) {
            foreach (self::PAGES as $path) {
                $header = $this->header($prefix.$path);
                $home = $prefix === '' ? '/' : '/ru/';

                $this->assertStringNotContainsString($lang === 'uk' ? 'Головна' : 'Главная', strip_tags($header), "{$lang} {$path}: no word for home in the header");
                preg_match('~<nav aria-label="menu">(.*?)</nav>~s', $header, $menu);
                $this->assertCount(1, $this->links($menu[1]), "{$lang} {$path}: the menu holds the cart alone");

                // Links to the home page, the switch of language aside (it carries hreflang).
                $toHome = array_filter($this->links(preg_replace('~<a[^>]*hreflang[^>]*>.*?</a>~s', '', $header)), fn (array $a) => $a[0] === $home);
                $this->assertCount(1, $toHome, "{$lang} {$path}: exactly one link to the home page");
                [, $inner] = array_values($toHome)[0];
                $this->assertStringStartsWith('<img', $inner, 'and it is the mark');
                $this->assertMatchesRegularExpression('~ alt="'.preg_quote(__('sites.brand_alt', [], $lang), '~').'"~u', $inner, 'whose alt reads in place of the picture');
                $this->assertNotSame('', __('sites.brand_alt', [], $lang));
                $this->assertSame($this->links($header)[0], array_values($toHome)[0], 'and it is the first link of the header');
            }
        }
    }

    public function test_the_cart_is_the_last_link_of_the_header_and_the_last_block_in_it(): void
    {
        foreach (['', '/ru'] as $prefix) {
            foreach (self::PAGES as $path) {
                $header = $this->header($prefix.$path);
                $last = array_slice($this->links($header), -1)[0];
                $this->assertSame($prefix.'/cart/', $last[0], "{$prefix}{$path}: the last link of the header is the cart");

                $this->assertSame(1, preg_match('~<nav aria-label="menu">.*?</nav>\s*$~s', preg_replace('~\s*</header>$~', '', $header)), "{$prefix}{$path}: the cart's block closes the header");
                $this->assertLessThan(strpos($header, '<nav aria-label="menu">'), strpos($header, '<nav aria-label="language">'), 'after the language switch');
                $this->assertLessThan(strpos($header, '<nav aria-label="menu">'), strpos($header, '<nav aria-label="contacts">'), 'after the contacts');
                $this->assertLessThan(strpos($header, '<nav aria-label="menu">'), strpos($header, '<nav aria-label="account">'), 'after the account');
            }
        }
    }
}
