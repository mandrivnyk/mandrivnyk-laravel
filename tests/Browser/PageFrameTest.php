<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-580: the page is a FRAME on a texture, as production is - not a narrow column on bare white.
 *
 * Both numbers are production's own, read off the prokat copy of the theme: the frame is 1280 px
 * (`.bg_tex .site_wrap`, supreme/css/site.css:522-526) and the content inside it 1170 px
 * (bootstrap-custom.css:886-890). The texture is `skulls.png` - the theme setting of the PROKAT site
 * (wa-data/.../supreme/theme.xml: site_bg=bg_tex, bg_tex=skulls.png, bg_color=#e4e4e4; the shop's own
 * theme has it switched off), and the live site prints the same pair inline in its head (checked 01.11).
 *
 * Why a browser: a stylesheet can be read, but «the texture is seen on either side of the frame, and the
 * frame casts a shadow» is geometry plus a real image load, and «below 1280 the pattern goes» is a media
 * query the sheet states and only the browser applies.
 * P-626: the cart wears the SOLAR theme from that card on, as the home, the category and the product
 * already do, so the page read here for the STOREFRONT's frame is `/favourites/` - one that still
 * wears it, needs no fixture and is not rate-limited (the sign-in page is, and twenty guards knocking
 * on it turned the browser suite red with 429s). The frame is leaving the site page by page; when the last one goes,
 * these claims go with it rather than being pointed at a fourth page.
 */
class PageFrameTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    private const READ = <<<'JS'
        const body = document.body.getBoundingClientRect();
        const html = getComputedStyle(document.documentElement);
        const bodyStyle = getComputedStyle(document.body);
        // The content container is `.frame` - the grid that holds `main` and the side column; `main` itself is
        // narrower on a wide screen, because 250 px of it is the catalogue beside the text.
        const content = document.querySelector('.frame').getBoundingClientRect();
        return [{
            viewport: window.innerWidth,
            // The width really available to the page: innerWidth counts the scrollbar, a block cannot fill it.
            available: document.documentElement.clientWidth,
            page: document.documentElement.scrollWidth,
            frame: Math.round(body.width),
            left: Math.round(body.left),
            content: Math.round(content.width),
            texture: html.backgroundImage,
            ground: html.backgroundColor,
            paper: bodyStyle.backgroundColor,
            shadow: bodyStyle.boxShadow,
        }];
    JS;

    public function test_on_a_wide_screen_the_frame_is_productions_1280_on_the_texture_with_a_shadow(): void
    {
        $this->product('p580-tent');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 900);
            $browser->visit($this->origin().'/favourites/');
            $seen = $browser->driver->executeScript(self::READ)[0];

            $this->assertSame(1600, $seen['viewport'], 'the window really is wider than the frame, so the rest means what it says');
            $this->assertSame(1280, $seen['frame'], 'the frame is production\'s 1280 px');
            $this->assertSame(1170, $seen['content'], 'and the content inside it production\'s 1170 px');
            // Centred: half of what is left over on each side. Counted from the width really available, not from the
            // window - a page tall enough for a scrollbar leaves 15 px less, and P-583/P-584 made every page that tall.
            $this->assertSame((int) round(($seen['available'] - 1280) / 2), $seen['left'], 'the frame is centred on the texture');
            $this->assertGreaterThan(100, $seen['left'], 'and there is a broad band of texture on each side of it');

            $this->assertStringContainsString('/images/bg-skulls.png', $seen['texture'], 'the texture is the legacy file, served from our own public/');
            $this->assertSame('rgb(228, 228, 228)', $seen['ground'], 'on production\'s #e4e4e4, which shows through the pattern');
            $this->assertSame('rgb(255, 255, 255)', $seen['paper'], 'the frame itself is white paper');
            $this->assertStringContainsString('rgba(0, 0, 0, 0.15)', $seen['shadow'], 'and casts production\'s shadow onto the texture');

            // The image is not merely named: it answers. A 404 here would leave the ground grey and nobody the wiser.
            $loaded = $browser->script(<<<'JS'
                return new Promise(done => {
                    const i = new Image();
                    i.onload = () => done(i.naturalWidth + 'x' + i.naturalHeight);
                    i.onerror = () => done('failed');
                    i.src = '/images/bg-skulls.png';
                });
            JS)[0];
            $this->assertSame('400x400', $loaded, 'the texture loads and is the legacy 400x400 tile');

            $browser->screenshot('p580-frame-1600');
        });
    }

    public function test_from_the_frames_own_width_down_the_pattern_goes_and_the_frame_is_rubber(): void
    {
        $this->product('p580-tent');

        $this->browse(function (Browser $browser) {
            // 1280 is production's own threshold: at the width where the gutters would be zero, the pattern is dropped.
            foreach ([1280, 1024, 375] as $width) {
                $this->viewport($browser, $width, 900);
                $browser->visit($this->origin().'/favourites/');
                $seen = $browser->driver->executeScript(self::READ)[0];

                $this->assertSame('none', $seen['texture'], "the pattern is gone at {$width} px, as production drops it (site.css:529-535)");
                $this->assertSame($seen['available'], $seen['frame'], "and the frame is rubber at {$width} px: it fills what the window leaves");
                $this->assertLessThanOrEqual($seen['viewport'], $seen['page'], "the page slides sideways at {$width} px: {$seen['page']} in {$seen['viewport']}");
                $browser->screenshot("p580-frame-{$width}");
            }
        });
    }
}
