<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-619, after the owner's review of 03.11. He opened the home page on a wide screen and found it broken in
 * three ways at once, all of them invisible on a narrow one: the content hugged the left edge in about a
 * thousand pixels, the right half showed a tiling pattern, and the mark was the live site's raster one.
 *
 * The first two had ONE cause - the solar page still wore the storefront's frame (`body { max-width: 1280 }`,
 * P-580) with `.sn { margin: 0 }` over it, so it could not centre; and the pattern was the texture `html`
 * carries under that frame. A test that reads the stylesheet cannot see this: both rules are correct on
 * their own, and only the browser says which one wins on a 2000 px screen.
 *
 * His review of 04.11 found the same two defects once more, at the FOOT of the page: the old raster mark
 * under the new one, and a silhouette of the footer's own that `cover` turned into two flat shapes. Both are
 * measured here for the same reason - the stylesheet is right on its own, and only the browser works out
 * what `cover` makes of a drawing 1600 x 500 inside a strip that short. The foot is also photographed, with
 * the page walked down to it a window at a time: the images below the fold are lazy, and a jump straight to
 * the bottom never asks for them.
 */
class SolarHomeTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    /** the two widths the owner named, and the one where his own screen sits */
    private const WIDTHS = [1440, 1680, 2000];

    public function test_on_a_wide_screen_the_home_is_centred_in_its_own_container_and_carries_no_storefront_texture(): void
    {
        $this->category('solar-home-cat', uk: 'Намети');

        $this->browse(function (Browser $browser) {
            foreach (self::WIDTHS as $width) {
                $this->viewport($browser, $width, 900);
                $browser->visit('http://'.config('sites.prokat.host').':8000/')->assertPresent('.sn-container');

                [$seen] = $browser->script(<<<'JS'
                    const box = document.querySelector('.sn-container').getBoundingClientRect();
                    const body = document.body.getBoundingClientRect();
                    const mark = document.querySelector('.sn-logo img');
                    const foot = document.querySelector('footer.sn-footer');
                    const hero = document.querySelector('.sn-hero > img');
                    const heroBox = hero.getBoundingClientRect();
                    const mainBox = document.querySelector('main#main').getBoundingClientRect();
                    const headBox = document.querySelector('header.sn-header').getBoundingClientRect();
                    const footBox = foot.getBoundingClientRect();
                    const footMark = foot.querySelector('.sn-logo img');
                    return [{
                        viewport: window.innerWidth,
                        page: document.documentElement.scrollWidth,
                        containerLeft: Math.round(box.left),
                        // the scrollbar is not page: the right edge is measured against the CLIENT width
                        containerRight: Math.round(document.documentElement.clientWidth - box.right),
                        containerWidth: Math.round(box.width),
                        bodyWidth: Math.round(body.width),
                        bodyLeft: Math.round(body.left),
                        htmlPaint: getComputedStyle(document.documentElement).backgroundImage,
                        bodyPaint: getComputedStyle(document.body).backgroundImage,
                        markSrc: mark ? mark.getAttribute('src') : null,
                        markWidth: mark ? Math.round(mark.getBoundingClientRect().width) : 0,
                        mainLeft: Math.round(mainBox.left),
                        mainRight: Math.round(mainBox.right),
                        headLeft: Math.round(headBox.left),
                        headRight: Math.round(headBox.right),
                        footLeft: Math.round(footBox.left),
                        footRight: Math.round(footBox.right),
                        heroSrc: hero.getAttribute('src'),
                        heroLoaded: hero.complete && hero.naturalWidth > 0,
                        heroNatural: [hero.naturalWidth, hero.naturalHeight],
                        heroCovers: Math.round(heroBox.width) >= Math.round(hero.parentElement.getBoundingClientRect().width),
                        footPaint: getComputedStyle(foot).backgroundImage,
                        footHeight: Math.round(foot.getBoundingClientRect().height),
                        footMarkSrc: footMark ? footMark.getAttribute('src') : null,
                        footMarkWidth: footMark ? Math.round(footMark.getBoundingClientRect().width) : 0,
                    }];
                JS)[0];

                fwrite(STDERR, "\nP-619 home at {$width} px: ".json_encode($seen, JSON_UNESCAPED_SLASHES)."\n");
                $browser->screenshot("p619-home-{$width}");

                $this->assertSame($width, $seen['viewport'], "the window really is {$width} px wide");
                $this->assertLessThanOrEqual($seen['viewport'], $seen['page'], 'the page does not slide sideways');

                // The body is the PAGE now, not a 1280 card on a texture.
                $this->assertSame(0, $seen['bodyLeft'], 'the body starts at the left edge of the window');
                $this->assertGreaterThanOrEqual($seen['viewport'] - 20, $seen['bodyWidth'], "the body is the width of the window at {$width} px, not the storefront's 1280 frame");

                // And the theme's own container is what holds the content, centred.
                $this->assertLessThanOrEqual(1320, $seen['containerWidth'], 'the container keeps the design max-width');
                $this->assertGreaterThan(1200, $seen['containerWidth'], 'and is not squeezed into the old frame');
                $this->assertEqualsWithDelta($seen['containerLeft'], $seen['containerRight'], 2, "the container is centred at {$width} px: left {$seen['containerLeft']}, right {$seen['containerRight']}");

                // The tiling pattern is the storefront's, and this is not the storefront.
                $this->assertStringNotContainsString('skulls', $seen['htmlPaint'], 'no storefront texture behind the solar page');
                $this->assertStringNotContainsString('skulls', $seen['bodyPaint']);

                // The mark is the designer's, not the live site's raster one.
                $this->assertSame('/images/solar/logo.svg', $seen['markSrc'], 'the mark of this theme is the one the kit ships');
                $this->assertGreaterThan(100, $seen['markWidth'], 'and it is drawn');

                // P-619, the owner's review of 04.11: the foot of the page wore the OLD site's mark under the
                // new one, and a second silhouette scaled by `cover` into two flat shapes. Both are read where
                // he read them - a wide screen, in a real Chrome - because what `cover` does to a drawing
                // 1600 x 500 inside a strip this short is a thing only the browser works out.
                $this->assertSame('/images/solar/logo.svg', $seen['footMarkSrc'], 'the foot of the page wears the mark of this theme');
                $this->assertGreaterThan(100, $seen['footMarkWidth'], 'and it is drawn');
                $this->assertSame('none', $seen['footPaint'], "the footer paints a silhouette of its own: {$seen['footPaint']}");

                // P-619, round seven (his review of 04.11): the middle of the page lines up with its own top
                // and bottom. It did not - `main` of the storefront is capped at the legacy 1170 px and
                // centred (P-580), so inside the theme's 1320 container the words stood narrower than the
                // header over them and inset from the logo. Read as EDGES, not as a width: what he saw was
                // two left margins that did not agree.
                $this->assertSame($seen['headLeft'], $seen['mainLeft'], "the content starts where the header does at {$width} px");
                $this->assertSame($seen['headRight'], $seen['mainRight'], "the content ends where the header does at {$width} px");
                $this->assertSame($seen['footLeft'], $seen['mainLeft'], 'the content and the footer share a left edge');
                $this->assertSame($seen['footRight'], $seen['mainRight'], 'the content and the footer share a right edge');

                // P-619, round five: the photograph the owner committed on 04.11. It is read as PAINTED, not as
                // written: a src in the markup is a guard's business, and what was wrong here was a hero with
                // nothing behind the words.
                $this->assertSame('/images/solar/hero.png', $seen['heroSrc']);
                $this->assertTrue($seen['heroLoaded'], 'the hero photograph did not load');
                $this->assertSame([1536, 1024], $seen['heroNatural'], 'the file behind the hero is the one the design ships');
                $this->assertTrue($seen['heroCovers'], 'the photograph does not fill the hero');

                // Down to the foot a window at a time, then its picture - for the owner's own eyes.
                $browser->script(<<<'JS'
                    let y = 0;
                    const step = () => {
                        y = Math.min(y + window.innerHeight, document.documentElement.scrollHeight);
                        window.scrollTo(0, y);
                        if (y < document.documentElement.scrollHeight - window.innerHeight) {
                            setTimeout(step, 120);
                        }
                    };
                    step();
                JS);
                $browser->pause(1500)->screenshot("p619-home-foot-{$width}");

                // The three tiles are lazy, so they are asked for AFTER the page has been walked down past
                // them - which is the only state in which a reader ever sees them.
                [$tiles] = $browser->script(<<<'JS'
                    return [Array.from(document.querySelectorAll('.sn-kit > img')).map(i => [i.getAttribute('src'), i.naturalWidth])];
                JS)[0];
                $this->assertCount(3, $tiles, 'the three ready-made sets of the design');
                foreach ($tiles as $i => [$src, $natural]) {
                    $this->assertSame('/images/solar/hero.png', $src, "tile {$i}");
                    $this->assertGreaterThan(0, $natural, "tile {$i} shows no picture");
                }
            }
        });
    }
}
