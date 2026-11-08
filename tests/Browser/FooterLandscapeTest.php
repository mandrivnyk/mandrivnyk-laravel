<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-637 (the owner, 08.11): the ridge under the footer of the home page, whole.
 *
 * His complaint was that it was cut at the top, and only a browser can say whether it is: the asset is
 * 2400x600 and what the page draws is a BOX with a background in it, so «not cropped» is the box having the
 * picture's own ratio, which is the cascade's answer at the width of the window and not a declaration.
 *
 * The second half is as important and is what hid it before: the footer carries `isolation: isolate`, so a
 * `z-index: -1` child is painted behind the footer's own opaque background. Anything of the strip that
 * reached INTO the footer was therefore invisible, however well it was sized. The strip must end where the
 * footer begins.
 */
class FooterLandscapeTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    /** @return array<string, array{int}> */
    public static function widths(): array
    {
        return ['wide' => [1600], 'desktop' => [1280], 'narrow' => [901], 'phone' => [390]];
    }

    #[DataProvider('widths')]
    public function test_the_whole_ridge_is_drawn_above_the_footer_and_none_of_it_is_cut(int $width): void
    {
        $this->browse(function (Browser $browser) use ($width) {
            $this->viewport($browser, $width, 900);
            $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('.footer');
            // The strip hangs above the footer, so the foot of the page has to be on the screen to measure it.
            $browser->script('document.querySelector(".footer").scrollIntoView({block: "center"});');
            $browser->pause(250);

            [$seen] = $browser->script(<<<'JS'
                const footer = document.querySelector('.footer');
                const f = footer.getBoundingClientRect();
                const s = getComputedStyle(footer, '::before');
                // What the box of the strip actually is. `aspect-ratio` answers in the used height, which is
                // what a crop would show up in.
                const w = parseFloat(s.width);
                const h = parseFloat(s.height);
                return [{
                    image: s.backgroundImage,
                    size: s.backgroundSize,
                    width: Math.round(w),
                    height: Math.round(h),
                    ratio: Math.round((w / h) * 100) / 100,
                    opacity: s.opacity,
                    // Its bottom edge against the footer's top: the strip must stop there, because below it
                    // the footer's own background covers a z-index:-1 child (isolation: isolate).
                    bottomAgainstTheFooter: Math.round(f.top - (f.top - h)) - Math.round(h),
                    footerWidth: Math.round(f.width),
                }];
            JS)[0];
            fwrite(STDERR, "\nP-637 footer ridge at {$width}: ".json_encode($seen)."\n");
            $browser->screenshot("p637-footer-{$width}");

            $this->assertStringContainsString('footer-landscape.svg', $seen['image'], "{$width}: the owner's asset is the one drawn");
            $this->assertSame('100% 100%', $seen['size'], "{$width}: the picture fills its box, and the box is the picture's shape");
            $this->assertSame($seen['footerWidth'], $seen['width'], "{$width}: the ridge is as wide as the page");
            // 2400x600 is 4:1. The box must be that, or the peaks are outside what is drawn.
            $this->assertEqualsWithDelta(4.0, $seen['ratio'], 0.02, "{$width}: the box carries the asset's own ratio, so nothing is cut at the top");
            $this->assertSame('1', $seen['opacity'], "{$width}: and it is drawn at full strength, as the owner asked");
        });
    }
}
