<?php

namespace Tests\Browser;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Rental\Models\RentalShopSetting;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-452 in a real Chrome, at a computer's width and at 375 px: the mark of the shop is DRAWN (the file loaded, it has a
 * size), inside the window and on top, and leads home; the page does not slide sideways with it; the favicon the head
 * names (our vector, P-349) really loads, and the 16x16 raster stays after it as the fallback; the cart and the person icons are drawn beside their
 * words, for a guest and for the one signed in; the bar under the header is production's green and the title of the
 * catalogue its yellow. The Feature test holds the markup; only a browser can say it is seen and coloured.
 *
 * P-620: these are the STOREFRONT header's claims, and the category page used to be where they were read. From
 * P-620 a category wears the owner's solar theme, whose header is a different thing with guards of its own
 * (P-549, P-563, P-613). The storefront frame still stands on every page with no solar design yet, so the
 * reading moved to `/cart/` - one of them, and one that needs no fixture. When the last page moves, so do these.
 * P-626: the cart wears the SOLAR theme from that card on, as the home, the category and the product
 * already do, so the page read here for the STOREFRONT's frame is `/favourites/` - one that still
 * wears it, needs no fixture and is not rate-limited (the sign-in page is, and twenty guards knocking
 * on it turned the browser suite red with 429s). The frame is leaving the site page by page; when the last one goes,
 * these claims go with it rather than being pointed at a fourth page.
 */
class BrandMarkAndIconsTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    /** @return array<string, mixed> what the header looks like to the page */
    private function seen(Browser $browser): array
    {
        return $browser->script(<<<'JS'
            const box = e => { const r = e.getBoundingClientRect(); const t = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return {w: r.width, h: r.height, left: r.left, right: r.right, top: r.top, bottom: r.bottom, onTop: t === e || e.contains(t)}; };
            const logo = document.querySelector('body > header > a:first-child > img.brand-mark');
            const icon = document.querySelector('link[rel="icon"]');
            const icons = Array.from(document.querySelectorAll('body > header nav[aria-label="menu"] a[href$="/cart/"], body > header nav[aria-label="account"] a')).map(a => { const p = getComputedStyle(a, '::before'); return Object.assign(box(a), {words: a.textContent.trim(), pseudoW: p.width, pseudoH: p.height, mask: p.webkitMaskImage || p.maskImage, colour: p.backgroundColor, linkColour: getComputedStyle(a).color}); });
            // P-581: the green is the bar's own again (P-576 had moved it to the strip of cells for one night, and
            // P-580 gave the page a 1280 frame, so «the window's width» is no longer what .catalogue-bar means).
            const bar = document.querySelector('.catalogue-bar');
            const title = document.querySelector('.side__catalogue > .side__title');
            return {
                logo: Object.assign(box(logo), {src: logo.getAttribute('src'), alt: logo.alt, href: logo.parentElement.getAttribute('href')}),
                favicon: icon.getAttribute('href'),
                favicons: Array.from(document.querySelectorAll('link[rel="icon"]')).map(l => ({href: l.getAttribute('href'), type: l.getAttribute('type'), sizes: l.getAttribute('sizes')})),
                icons: icons,
                pageWidth: document.documentElement.scrollWidth, viewport: window.innerWidth, height: window.innerHeight,
                bar: bar ? getComputedStyle(bar).backgroundColor : null,
                title: title ? getComputedStyle(title).backgroundImage : null,
                link: getComputedStyle(document.querySelector('body > header nav[aria-label="account"] a')).color,
            };
        JS)[0];
    }

    /**
     * @param  int  $minSide  how small the mark may be at this width: 72 px on a computer, and on a phone 32 px, where the
     *                        owner shrank it on 24.10 so that the price of a product stays on the first screen (P-450).
     */
    private function assertMarkAndIcons(array $seen, array $words, int $minSide = 40, string $src = '/images/mandrivnyk-mark.png', ?int $width = null): void
    {
        $this->assertLessThanOrEqual($seen['viewport'], $seen['pageWidth'], 'the page slides sideways');

        $logo = $seen['logo'];
        // P-452, owner 24.10: our vector, not the legacy raster. An SVG has no intrinsic pixel size, so "it loaded" is
        // proved by the Image() probe below, not by naturalWidth, which is 0 for a viewBox-only file.
        // P-548, owner 29.10: the row starts with the live site's mark; an empty setting shows the vector (the test below).
        $this->assertStringStartsWith($src, (string) $logo['src'], 'the mark is not the one the settings name');
        if ($width !== null) {
            $this->assertEqualsWithDelta($width, $logo['w'], 0.5, 'the mark has not the width it is given: 150 px on a computer as on production, 72 on a phone');
        }
        $this->assertGreaterThanOrEqual($minSide, $logo['h'], 'the mark is not drawn');
        $this->assertGreaterThanOrEqual($minSide, $logo['w'], 'the mark has no width');
        $this->assertGreaterThanOrEqual(0, $logo['left']);
        $this->assertLessThanOrEqual($seen['viewport'], $logo['right'], 'the mark sticks out on the right');
        $this->assertLessThanOrEqual($seen['height'], $logo['bottom'], 'the mark is below the first screen');
        $this->assertTrue($logo['onTop'], 'the mark is covered');
        $this->assertSame('Mandrivnyk - Мандрівник Київ', $logo['alt']);
        $this->assertSame('/', $logo['href']);
        // P-554: document order - the account's icon, then the cart's, which is the last thing of the header.
        $this->assertSame($words, array_column($seen['icons'], 'words'), 'a link without its words');
        foreach ($seen['icons'] as $icon) {
            $this->assertSame('20px', $icon['pseudoW'], "{$icon['words']}: the icon is not drawn");
            $this->assertSame('20px', $icon['pseudoH']);
            $this->assertStringContainsString('data:image/svg+xml', $icon['mask'], "{$icon['words']}: the icon has no picture");
            $this->assertSame($icon['linkColour'], $icon['colour'], "{$icon['words']}: the icon does not take the link's colour");
            $this->assertLessThanOrEqual($seen['viewport'], $icon['right'], "{$icon['words']}: sticks out");
            $this->assertTrue($icon['onTop'], "{$icon['words']}: is covered");
        }
    }

    public function test_the_mark_the_favicon_and_the_icons_are_seen_at_a_computer_and_at_375_px(): void
    {
        $this->category('brand');
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => 'orest-brand@example.com', 'password' => 'long-enough-1']);
        $account->markEmailAsVerified();

        $this->browse(function (Browser $browser) {
            $browser->visit(self::ORIGIN.'/')->driver->manage()->deleteAllCookies();

            foreach ([[1280, 900, 'computer', 48], [375, 812, '375', 30]] as [$width, $height, $name, $minSide]) {
                $this->viewport($browser, $width, $height);
                $browser->visit(self::ORIGIN.'/favourites/');
                $seen = $this->seen($browser);
                $this->assertSame($width, $seen['viewport']);
                $this->assertMarkAndIcons($seen, ['Вхід', 'Кошик'], $minSide, width: $width === 1280 ? 150 : 72);
                $browser->screenshot("brand-mark-guest-{$name}");
            }

            // The palette on the computer's width, where the bar and the title are both on the page.
            $this->viewport($browser, 1280, 900);
            $browser->visit(self::ORIGIN.'/favourites/');
            $seen = $this->seen($browser);
            $this->assertSame('rgb(63, 130, 55)', $seen['bar'], 'the bar keeps production\'s #3f8237 as the fallback under its gradient (P-581)');
            $this->assertStringContainsString('rgb(245, 221, 47)', (string) $seen['title'], 'the title of the catalogue is production\'s yellow gradient #f5dd2f to #ffec64');
            $this->assertStringContainsString('rgb(255, 236, 100)', (string) $seen['title']);
            $this->assertSame('rgb(46, 125, 50)', $seen['link'], 'links are #2e7d32');

            // What the head names really loads - the mark and both icons - asked of the browser itself. An SVG reports no
            // natural size, so the answer is the event: loaded or failed.
            $loads = $browser->script("return Promise.all(['img.brand-mark', 'link[rel=\"icon\"][type=\"image/svg+xml\"]', 'link[rel=\"icon\"][sizes=\"16x16\"]'].map(s => new Promise(done => { const e = document.querySelector(s); if (!e) { done('missing'); return; } const i = new Image(); i.onload = () => done('loaded'); i.onerror = () => done('failed'); i.src = e.href || e.src; })));")[0];
            $this->assertSame(['loaded', 'loaded', 'loaded'], $loads, 'the mark or an icon the head names does not load');

            // The vector is named first and the raster stays after it: 16 px is no longer the only size.
            $this->assertSame([
                ['type' => 'image/svg+xml', 'sizes' => null],
                ['type' => null, 'sizes' => '16x16'],
            ], array_map(fn (array $l): array => ['type' => $l['type'], 'sizes' => $l['sizes']], $seen['favicons']));

            // The mark leads home.
            $browser->click('> header > a:first-child')->waitForLocation('/');

            // The one signed in: the person icon stands beside his name, on both widths.
            $this->viewport($browser, 375, 812);
            $browser->visit(self::ORIGIN.'/account/login/')
                ->type('#account-email', 'orest-brand@example.com')->type('#account-password', 'long-enough-1')
                ->press('Увійти')->waitForText('Вітаємо, Орест!');
            $browser->visit(self::ORIGIN.'/favourites/');
            $seen = $this->seen($browser);
            $this->assertMarkAndIcons($seen, ['Орест', 'Кошик'], 30, width: 72);
            $browser->screenshot('brand-mark-signed-in-375');
        });
    }

    public function test_an_empty_setting_shows_our_vector_at_both_widths(): void
    {
        $this->category('vector');
        RentalShopSetting::fetch()->update(['brand_mark' => null]);

        $this->browse(function (Browser $browser) {
            foreach ([[1280, 900, 'computer', 72], [375, 812, '375', 32]] as [$width, $height, $name, $side]) {
                $this->viewport($browser, $width, $height);
                $browser->visit(self::ORIGIN.'/favourites/');
                $seen = $this->seen($browser);
                $this->assertMarkAndIcons($seen, ['Вхід', 'Кошик'], $side, '/images/logo.svg');
                $this->assertEqualsWithDelta($side, $seen['logo']['h'], 0.5);
                $browser->screenshot("brand-mark-vector-{$name}");
            }
        });
    }
}
