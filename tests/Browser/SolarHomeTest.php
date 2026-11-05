<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-629: the home page in SOLAR v3, in a real Chrome.
 *
 * The card asks for a page that matches `docs/design/solar-v3-kit/preview.html` on a wide screen and on a
 * phone, and three of its lines can only be said by a browser: that the face really is Manrope and not the
 * fallback, that the photograph is PAINTED and not merely written in the markup, and that the page does not
 * slide sideways at any of the widths the card names.
 *
 * It replaces the measurement P-619 made of the first solar home - the same three questions, asked of the
 * page that now stands there. What was proved then and still matters is kept: the content lines up with the
 * header and the footer (his review of 04.11), and the page carries no storefront texture behind it.
 */
class SolarHomeTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    /** The widths of the card, and the two wide ones the owner reads the page on. */
    private const WIDTHS = [2000, 1680, 1440, 1024, 768, 390, 375, 320];

    public function test_the_home_is_v3_at_every_width_the_card_names(): void
    {
        $this->category('v3-cat', uk: 'Намети');

        $this->browse(function (Browser $browser) {
            foreach (self::WIDTHS as $width) {
                $this->viewport($browser, $width, 900);
                $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('main#main.container');

                [$seen] = $browser->script(<<<'JS'
                    const box = document.querySelector('main#main.container').getBoundingClientRect();
                    const head = document.querySelector('header.site-header .header-main').getBoundingClientRect();
                    const foot = document.querySelector('footer.footer .footer-main').getBoundingClientRect();
                    const hero = document.querySelector('.hero-photo');
                    const over = [];
                    for (const el of document.querySelectorAll('body *')) {
                        const s = getComputedStyle(el);
                        if (s.display === 'none' || s.visibility === 'hidden' || s.position === 'fixed') continue;
                        const r = el.getBoundingClientRect();
                        if (r.width === 0) continue;
                        if (r.right > window.innerWidth + 1 || r.left < -1) {
                            over.push(el.tagName.toLowerCase() + (typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).join('.') : ''));
                        }
                    }
                    return [{
                        viewport: window.innerWidth,
                        page: document.documentElement.scrollWidth,
                        over: over.slice(0, 6),
                        containerWidth: Math.round(box.width),
                        containerLeft: Math.round(box.left),
                        containerRight: Math.round(document.documentElement.clientWidth - box.right),
                        headLeft: Math.round(head.left),
                        headRight: Math.round(head.right),
                        footLeft: Math.round(foot.left),
                        footRight: Math.round(foot.right),
                        mainLeft: Math.round(box.left),
                        mainRight: Math.round(box.right),
                        // The face of the page, as the browser resolved it - not as the stylesheet asked.
                        font: getComputedStyle(document.body).fontFamily.split(',')[0].replace(/"/g, ''),
                        manrope: document.fonts.check('800 32px Manrope'),
                        heroSrc: hero ? hero.getAttribute('src') : null,
                        heroPainted: hero ? (hero.complete && hero.naturalWidth > 0) : false,
                        heroNatural: hero ? [hero.naturalWidth, hero.naturalHeight] : null,
                        // P-620/P-629: a field under 16 px makes iOS zoom the whole page when it takes focus.
                        fields: [].map.call(document.querySelectorAll('.finder input[type=date], .search input'), e => Math.round(parseFloat(getComputedStyle(e).fontSize))),
                        htmlPaint: getComputedStyle(document.documentElement).backgroundImage,
                        bodyPaint: getComputedStyle(document.body).backgroundImage,
                        // The landscape of v3 is drawn by the theme's own pseudo-elements - in the margins
                        // of the page and before the footer - and not as a ground under the content.
                        marginPaint: getComputedStyle(document.body, '::before').backgroundImage,
                        footerPaint: getComputedStyle(document.querySelector('.footer'), '::before').backgroundImage,
                    }];
                JS)[0];

                fwrite(STDERR, "\nP-629 home at {$width} px: ".json_encode($seen, JSON_UNESCAPED_SLASHES)."\n");
                $browser->screenshot("p629-home-{$width}");

                $this->assertSame($width, $seen['viewport'], "the window really is {$width} px wide");
                $this->assertLessThanOrEqual($seen['viewport'], $seen['page'], "the page slides sideways at {$width} px: ".json_encode($seen['over'], JSON_UNESCAPED_UNICODE));

                // The container of v3 is 1280 at most, centred, and the content lines up with the chrome.
                $this->assertLessThanOrEqual(1280, $seen['containerWidth'], 'the container keeps the width of the kit');
                $this->assertEqualsWithDelta($seen['containerLeft'], $seen['containerRight'], 2, "the container is centred at {$width} px");
                $this->assertSame($seen['headLeft'], $seen['mainLeft'], "the content starts where the header does at {$width} px");
                $this->assertSame($seen['footRight'], $seen['mainRight'], "the content ends where the footer does at {$width} px");

                // Manrope, locally, and really used.
                $this->assertSame('Manrope', $seen['font'], 'the page is set in the face the kit ships');
                $this->assertTrue($seen['manrope'], 'Manrope is loaded, not merely named');

                // The photograph, painted.
                $this->assertSame('/images/solar/v3/hero.webp', $seen['heroSrc']);
                $this->assertTrue($seen['heroPainted'], 'the hero photograph did not load');
                $this->assertSame([1536, 1024], $seen['heroNatural']);

                $this->assertCount(3, $seen['fields'], 'the search and the two dates');
                if ($width <= 600) {
                    foreach ($seen['fields'] as $i => $size) {
                        $this->assertGreaterThanOrEqual(16, $size, "field {$i} zooms an iPhone at {$width} px");
                    }
                }

                // The texture of the storefront's own frame is not behind this page.
                $this->assertStringNotContainsString('skulls', $seen['htmlPaint']);
                $this->assertStringNotContainsString('skulls', $seen['bodyPaint']);
                // And the landscape of the kit IS - in the margins of the page, which is where it draws it.
                // The margins are where the landscape stands, so it stands where there ARE margins: the kit
                // turns it off below 900 px, measured here - 1024 draws it, 768 does not.
                if ($width >= 900) {
                    $this->assertStringContainsString('landscape.svg', $seen['marginPaint'], "the landscape of v3 stands in the margins at {$width} px");
                }
                $this->assertStringContainsString('landscape.svg', $seen['footerPaint'], 'and before the footer');
                $this->assertSame('none', $seen['bodyPaint'], 'and it is not a ground under the content');
            }
        });
    }
}
