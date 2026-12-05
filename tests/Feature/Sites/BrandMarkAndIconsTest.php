<?php

namespace Tests\Feature\Sites;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Support\Sites\StorefrontLook;
use Tests\TestCase;

/**
 * P-452: the shop is recognised by its mark and by the colours of its look. Held here: the mark of the shop stands in the
 * header of every kind of page and leads home, with the alt production gives it; the favicon is a real image (it was a
 * file of 0 bytes answered with 200); the cart and the person icons are drawn into the header, are decorative, and never
 * stand alone (their words are beside them); and the files that carry all this are ours, in public/, not read from the legacy copy.
 * What a real Chrome shows (the mark seen, the page not sliding at 375 px) is tests/Browser/BrandMarkAndIconsTest.
 * P-626: the cart wears the owner's SOLAR theme from this card on, as the home (P-619), the category
 * (P-620) and the product (P-623) already do. What is asked here is the STOREFRONT's frame, so the page
 * read is one that still wears it - `/favourites/`, which needs no fixture. NOT the sign-in page:
 * it is rate-limited (five a minute, P-? `customer-account`), and twenty guards knocking on it turned
 * the whole browser suite red with 429s. The frame is leaving the
 * site page by page; when the last one goes, these claims go with it rather than being pointed somewhere
 * else again.
 */
class BrandMarkAndIconsTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function header(TestResponse $response): string
    {
        preg_match('~<header[^>]*>(.*?)</header>~s', $response->getContent(), $m);

        return $m[1] ?? '';
    }

    public function test_the_mark_of_the_shop_stands_in_the_header_of_every_kind_of_page_and_leads_home(): void
    {
        $this->category('mark');
        // P-548: a shop's row now starts with the live site's mark; this test pins the markup of the VECTOR, which is what an empty setting shows.
        RentalShopSetting::fetch()->update(['brand_mark' => null]);

        // P-619 (the owner's review of 03.11, finding 2): a page in the SOLAR theme carries the mark the
        // designer drew for it - graphite mountains with a sun - and not the live site's one. Two themes,
        // two marks, and each is asked for where it stands; both lead home and both say the same word in
        // place of the picture, which is what a reader follows.
        // P-629: the home wears v3 and carries the mark of THAT kit; the category still wears the first
        // solar and carries its 390x80 one. Two kits, two files, each asked for where it stands.
        // P-630: the category wears the v3 chrome now too, so both pages of the theme carry its mark; the
        // first solar's 390x80 one is on no page at all any more.
        $v3 = ['/', '/category/mark/'];
        $solar = [];

        foreach (['uk' => '', 'ru' => '/ru'] as $locale => $prefix) {
            foreach (['/', '/category/mark/', '/favourites/', '/no-such-page-anywhere/'] as $path) {
                $header = $this->header($this->get($this->at($prefix.$path)));
                if (in_array($path, $v3, true)) {
                    $mark = '<img class="brand-mark" src="/images/solar/v3/logo\.svg" alt="Mandrivnyk - Мандрівник Київ" width="254" height="54">';
                    $link = '<a class="brand" href="'.preg_quote($prefix.'/', '~').'">';
                } else {
                    $mark = in_array($path, $solar, true)
                        ? '<img class="brand-mark" src="/images/solar/logo\.svg" width="390" height="80" alt="Mandrivnyk - Мандрівник Київ">'
                        : '<img class="brand-mark" src="/images/logo\.svg" width="64" height="64" alt="Mandrivnyk - Мандрівник Київ">';
                    $link = '<a href="'.preg_quote($prefix.'/', '~').'">';
                }

                $this->assertMatchesRegularExpression('~'.$link.$mark.'</a>~', $header, "{$locale} {$path}");
            }
        }
    }

    public function test_the_favicon_is_a_real_image_named_in_the_head_and_the_mark_is_ours(): void
    {
        // P-452, owner 24.10: the mark is our vector from P-349, so the icon has no ceiling of 16 px; the raster stays only as the fallback.
        $vector = (string) file_get_contents(public_path('images/logo.svg'));
        $this->assertStringContainsString('<svg', $vector, 'the mark named in the head is not an SVG');
        $this->assertStringContainsString('viewBox="0 0 64 64"', $vector, 'without a viewBox an SVG icon has no shape to scale');
        $this->assertFileDoesNotExist(public_path('images/mandrivnyk-logo.png'), 'the legacy raster is not kept beside our own mark');

        $this->assertGreaterThan(0, filesize(public_path('favicon.ico')), 'a file of 0 bytes is answered with 200 and shown as nothing');
        $this->assertSame([16, 16], array_slice(getimagesize(public_path('favicon.ico')), 0, 2), 'the fallback is production\'s 16 x 16');

        $html = $this->get($this->at('/'))->getContent();
        $this->assertSame(1, preg_match_all('~<link rel="icon" href="/images/logo\.svg\?v='.filemtime(public_path('images/logo.svg')).'" type="image/svg\+xml">~', $html), 'the vector icon is not named first');
        $this->assertSame(1, preg_match_all('~<link rel="icon" href="/favicon\.ico\?v='.filemtime(public_path('favicon.ico')).'" sizes="16x16">~', $html), 'the raster fallback is not named');
    }

    public function test_nothing_is_read_from_the_legacy_copy_and_no_icon_library_is_added(): void
    {
        // P-657: the storefront's look is a SET of files now, and the whole of it is read here - a rule with
        // an outside address would otherwise only have to move to another file of the set to escape.
        $sources = StorefrontLook::css();
        foreach ([
            'resources/views/sites/prokat/layouts/app.blade.php',
            'resources/views/sites/prokat/partials/stylesheets.blade.php',
            'resources/views/sites/prokat/partials/header.blade.php',
            'resources/views/sites/prokat/partials/menu.blade.php',
        ] as $file) {
            $sources .= file_get_contents(base_path($file));
        }

        foreach (['wa-data', 'font-awesome', 'fontawesome', 'url(http', 'src="http', 'href="http', '../legacy', '/legacy/'] as $needle) {
            $this->assertStringNotContainsString($needle, strtolower($sources), $needle);
        }
        $this->assertFileDoesNotExist(base_path('node_modules'));
        $this->assertFileDoesNotExist(base_path('package.json'));
    }

    public function test_the_cart_and_the_way_in_keep_their_words_and_the_icons_are_drawn_by_the_stylesheet_beside_them(): void
    {
        // P-619: a page that still wears the storefront's own header; the home page is the SOLAR theme now.
        $header = $this->header($this->get($this->at('/favourites/')));

        // The words are in the link and nothing else is: the icon is a pseudo-element, so it can never stand alone.
        // P-593: the cart's link now carries the two sentences the script writes into it (data-cart-*), so what is
        // asked is that the WORD is the whole of its text - the icon is still a pseudo-element and still cannot
        // stand alone.
        $this->assertSame(1, preg_match('~<a href="/cart/"[^>]*>Кошик</a>~', $header), $header);
        $this->assertStringContainsString('<a href="/account/login/">Вхід</a>', $header);
        $this->assertStringNotContainsString('<i ', $header);

        // P-617, owner 03.11: there IS `<svg>` in the header now, and it is a named exception to P-452 rather than
        // a drift away from it. Viber, Telegram and WhatsApp are drawn in their BRAND colours, because in one
        // colour Viber and WhatsApp are both a handset in a bubble and cannot be told apart - and a
        // `currentColor` mask cannot hold three colours. So the exception is bounded here instead of the ban
        // being dropped: every `<svg>` of the header is inside one of those three links, and the cart's and the
        // person's signs are still masks (asked below).
        $this->assertSame(3, substr_count($header, '<svg'), 'the header has an <svg> that is not one of the three messengers');
        $this->assertSame(3, preg_match_all('~<a class="contact-way" href="[^"]+"[^>]*aria-label="(?:Viber|Telegram|WhatsApp)"[^>]*>\s*<svg~', $header), 'an <svg> stands somewhere other than a messenger link');
        // The drawing is decoration: the name of each is the LINK's, which is what a reader speaks.
        $this->assertSame(3, substr_count($header, '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"'));

        $css = StorefrontLook::css();
        $this->assertSame(1, preg_match('~nav\[aria-label="menu"\] a\[href\$="/cart/"\]::before \{ -webkit-mask-image: url\("data:image/svg\+xml,[^"]*~', $css));
        $this->assertSame(1, preg_match('~nav\[aria-label="account"\] a::before \{ -webkit-mask-image: url\("data:image/svg\+xml,~', $css));
    }

    public function test_the_one_signed_in_has_his_name_beside_the_same_icon(): void
    {
        $account = CustomerAccount::create(['name' => 'Олена Покупець', 'email' => 'icon@example.test', 'password' => 'long-enough-1']);
        $account->markEmailAsVerified();
        foreach ($this->get($this->at('/account/login/'))->headers->getCookies() as $cookie) {
            $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        }
        $response = $this->post($this->at('/account/login/'), ['email' => 'icon@example.test', 'password' => 'long-enough-1'])->assertStatus(303);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        }

        // The one signed in cannot be read on the page he signs in on - it sends him away. His cabinet is a
        // page of the storefront frame too, and it is where his name is in the header.
        $header = $this->header($this->get($this->at('/account/')));

        $this->assertStringContainsString('<a href="/account/">Олена Покупець</a>', $header);
        $this->assertStringNotContainsString('Вхід', $header);
    }
}
