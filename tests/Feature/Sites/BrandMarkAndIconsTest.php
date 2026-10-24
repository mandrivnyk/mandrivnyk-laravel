<?php

namespace Tests\Feature\Sites;

use App\Modules\Customers\Models\CustomerAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-452: the shop is recognised by its mark and by the colours of its look. Held here: the mark of the shop stands in the
 * header of every kind of page and leads home, with the alt production gives it; the favicon is a real image (it was a
 * file of 0 bytes answered with 200); the cart and the person icons are drawn into the header, are decorative, and never
 * stand alone (their words are beside them); and the files that carry all this are ours, in public/, not read from the legacy copy.
 * What a real Chrome shows (the mark seen, the page not sliding at 375 px) is tests/Browser/BrandMarkAndIconsTest.
 */
class BrandMarkAndIconsTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function header(TestResponse $response): string
    {
        preg_match('~<header>(.*?)</header>~s', $response->getContent(), $m);

        return $m[1] ?? '';
    }

    public function test_the_mark_of_the_shop_stands_in_the_header_of_every_kind_of_page_and_leads_home(): void
    {
        $this->category('mark');

        foreach (['uk' => '', 'ru' => '/ru'] as $locale => $prefix) {
            foreach (['/', '/category/mark/', '/cart/', '/account/login/', '/no-such-page-anywhere/'] as $path) {
                $header = $this->header($this->get($this->at($prefix.$path)));

                $this->assertMatchesRegularExpression('~<a href="'.preg_quote($prefix.'/', '~').'"><img class="brand-mark" src="/images/mandrivnyk-logo\.png" width="150" height="137" alt="Mandrivnyk - Мандрівник Київ"></a>~', $header, "{$locale} {$path}");
            }
        }
    }

    public function test_the_favicon_is_a_real_image_named_in_the_head_and_the_mark_is_ours(): void
    {
        $this->assertGreaterThan(0, filesize(public_path('favicon.ico')), 'a file of 0 bytes is answered with 200 and shown as nothing');
        $this->assertSame([16, 16], array_slice(getimagesize(public_path('favicon.ico')), 0, 2), 'production\'s icon: 16 x 16');
        $this->assertSame([150, 137], array_slice(getimagesize(public_path('images/mandrivnyk-logo.png')), 0, 2));

        $html = $this->get($this->at('/'))->getContent();
        $this->assertSame(1, preg_match_all('~<link rel="icon" href="/favicon\.ico\?v='.filemtime(public_path('favicon.ico')).'">~', $html));
    }

    public function test_nothing_is_read_from_the_legacy_copy_and_no_icon_library_is_added(): void
    {
        $sources = '';
        foreach (['resources/views/sites/prokat/layouts/app.blade.php', 'resources/views/sites/prokat/partials/header.blade.php', 'resources/views/sites/prokat/partials/menu.blade.php', 'public/css/storefront.css'] as $file) {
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
        $header = $this->header($this->get($this->at('/')));

        // The words are in the link and nothing else is: the icon is a pseudo-element, so it can never stand alone.
        $this->assertStringContainsString('<a href="/cart/">Кошик</a>', $header);
        $this->assertStringContainsString('<a href="/account/login/">Вхід</a>', $header);
        $this->assertStringNotContainsString('<svg', $header);
        $this->assertStringNotContainsString('<i ', $header);

        $css = file_get_contents(public_path('css/storefront.css'));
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

        $header = $this->header($this->get($this->at('/cart/')));

        $this->assertStringContainsString('<a href="/account/">Олена Покупець</a>', $header);
        $this->assertStringNotContainsString('Вхід', $header);
    }
}
