<?php

namespace Tests\Browser;

use App\Modules\Customers\Models\CustomerAccount;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-452 in a real Chrome, at a computer's width and at 375 px: the mark of the shop is DRAWN (the file loaded, it has a
 * size), inside the window and on top, and leads home; the page does not slide sideways with it; the favicon the head
 * names loads as an image of 16 px (the empty file would not); the cart and the person icons are drawn beside their
 * words, for a guest and for the one signed in; the bar under the header is production's green and the title of the
 * catalogue its yellow. The Feature test holds the markup; only a browser can say it is seen and coloured.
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
            const bar = document.querySelector('.catalogue-bar');
            const title = document.querySelector('.side__catalogue > .side__title');
            return {
                logo: Object.assign(box(logo), {natural: logo.naturalWidth, alt: logo.alt, href: logo.parentElement.getAttribute('href')}),
                favicon: icon.getAttribute('href'),
                icons: icons,
                pageWidth: document.documentElement.scrollWidth, viewport: window.innerWidth, height: window.innerHeight,
                bar: bar ? getComputedStyle(bar).backgroundColor : null,
                title: title ? getComputedStyle(title).backgroundImage : null,
                link: getComputedStyle(document.querySelector('body > header nav[aria-label="account"] a')).color,
            };
        JS)[0];
    }

    private function assertMarkAndIcons(array $seen, array $words): void
    {
        $this->assertLessThanOrEqual($seen['viewport'], $seen['pageWidth'], 'the page slides sideways');

        $logo = $seen['logo'];
        $this->assertGreaterThan(0, $logo['natural'], 'the mark did not load');
        $this->assertSame(150, $logo['natural']);
        $this->assertGreaterThan(40, $logo['h'], 'the mark is not drawn');
        $this->assertGreaterThanOrEqual(0, $logo['left']);
        $this->assertLessThanOrEqual($seen['viewport'], $logo['right'], 'the mark sticks out on the right');
        $this->assertLessThanOrEqual($seen['height'], $logo['bottom'], 'the mark is below the first screen');
        $this->assertTrue($logo['onTop'], 'the mark is covered');
        $this->assertSame('Mandrivnyk - Мандрівник Київ', $logo['alt']);
        $this->assertSame('/', $logo['href']);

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

            foreach ([[1280, 900, 'computer'], [375, 812, '375']] as [$width, $height, $name]) {
                $this->viewport($browser, $width, $height);
                $browser->visit(self::ORIGIN.'/category/brand/');
                $seen = $this->seen($browser);
                $this->assertSame($width, $seen['viewport']);
                $this->assertMarkAndIcons($seen, ['Кошик', 'Вхід']);
                $browser->screenshot("brand-mark-guest-{$name}");
            }

            // The palette on the computer's width, where the bar and the title are both on the page.
            $this->viewport($browser, 1280, 900);
            $browser->visit(self::ORIGIN.'/category/brand/');
            $seen = $this->seen($browser);
            $this->assertSame('rgb(63, 130, 55)', $seen['bar'], 'the bar is production\'s green #3f8237');
            $this->assertStringContainsString('rgb(245, 221, 47)', (string) $seen['title'], 'the title of the catalogue is production\'s yellow gradient #f5dd2f to #ffec64');
            $this->assertStringContainsString('rgb(255, 236, 100)', (string) $seen['title']);
            $this->assertSame('rgb(46, 125, 50)', $seen['link'], 'links are #2e7d32');

            // The favicon the head names is an image of 16 px, as the browser loads it.
            $favicon = $browser->script("return new Promise(done => { const i = new Image(); i.onload = () => done([i.naturalWidth, i.naturalHeight]); i.onerror = () => done([0, 0]); i.src = document.querySelector('link[rel=\"icon\"]').href; });")[0];
            $this->assertSame([16, 16], $favicon, 'the favicon does not load as an image');

            // The mark leads home.
            $browser->click('> header > a:first-child')->waitForLocation('/');

            // The one signed in: the person icon stands beside his name, on both widths.
            $this->viewport($browser, 375, 812);
            $browser->visit(self::ORIGIN.'/account/login/')
                ->type('#account-email', 'orest-brand@example.com')->type('#account-password', 'long-enough-1')
                ->press('Увійти')->waitForText('Вітаємо, Орест!');
            $browser->visit(self::ORIGIN.'/category/brand/');
            $seen = $this->seen($browser);
            $this->assertMarkAndIcons($seen, ['Кошик', 'Орест']);
            $browser->screenshot('brand-mark-signed-in-375');
        });
    }
}
