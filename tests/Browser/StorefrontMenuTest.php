<?php

namespace Tests\Browser;

use Facebook\WebDriver\WebDriverKeys;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesAMenuFixture;
use Tests\DuskTestCase;

/**
 * P-451: the menu of the storefront in a real Chrome. The Feature test counts links in the markup; what only a browser
 * says is whether the bar and the catalogue can be USED: a details opens by a click, the dots reveal the rest, the page
 * does not slide sideways at 375 px, and the blog links lead to pages that answer.
 */
class StorefrontMenuTest extends DuskTestCase
{
    use CreatesAMenuFixture;

    private function base(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    public function test_on_a_wide_screen_the_dots_open_the_rest_the_catalogue_opens_its_sections_and_the_blog_links_answer(): void
    {
        $this->menuFixture();
        $this->product('mn-prod');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 800);
            $browser->visit($this->base().'/product/mn-prod/')
                ->assertVisible('.catalogue-bar a[href="/category/mn-tents/"]')
                ->assertVisible('.catalogue-bar > ul > li > a[href="/category/remont-turisticheskogo-snaryazheniya/"]')
                ->assertMissing('.catalogue-bar__more a[href="/category/mn-extra/"]');

            // the dots: the rest of the roots is hidden until they are pressed (P-558: the repair is no longer among them, it is the 4th cell)
            $browser->click('.catalogue-bar__more summary')
                ->assertVisible('.catalogue-bar__more a[href="/category/mn-extra/"]');

            // the list floats over the page, so it is closed again before the side is used
            $browser->click('.catalogue-bar__more summary')->assertMissing('.catalogue-bar__more a[href="/category/mn-extra/"]');

            // the side catalogue: a root opens its sub-section, which opens its own
            $browser->assertVisible('.side__catalogue a[href="/category/mn-tents/"]')
                ->assertMissing('.side__catalogue a[href="/category/mn-tent-2/"]')
                ->click('.side__catalogue details > summary > .side__toggle')
                ->assertVisible('.side__catalogue a[href="/category/mn-tent-2/"]')
                ->assertMissing('.side__catalogue a[href="/category/mn-tent-2-light/"]')
                ->click('.side__catalogue details details > summary > .side__toggle')
                ->assertVisible('.side__catalogue a[href="/category/mn-tent-2-light/"]')
                ->assertVisible('.side__apart a[href="/category/remont-turisticheskogo-snaryazheniya/"]');

            // the blog block: three posts with dates, the link to all of them, every link answers 200
            $browser->assertVisible('.side__blog')->assertSeeIn('.side__blog', 'Усі записи')->assertSeeIn('.side__blog', '21 квітня 2024');
            // synchronous requests: Dusk's script() returns at once and cannot wait for a promise
            [[$hrefs, $statuses]] = $browser->script(<<<'JS'
                const hrefs = [...document.querySelectorAll('.side__blog a')].map(a => a.getAttribute('href'));
                const statuses = hrefs.map(h => { const x = new XMLHttpRequest(); x.open('GET', h, false); x.send(); return x.status; });
                return [hrefs, statuses];
            JS);
            $this->assertCount(4, $hrefs, 'three posts and the link to all of them');
            $this->assertSame([200, 200, 200, 200], $statuses, 'every link of the blog block answers 200: '.json_encode($hrefs));
            $this->assertSame('/turistichniy-prokat-mandrivnyk/', end($hrefs));
            $browser->screenshot('storefront-menu-wide');
        });
    }

    /**
     * P-576 (owner's two findings of 31.10, his recommendations taken on 01.11 under «роби без мене»):
     *
     *  (a) the cell the visitor stands in carries NO line - P-557 took the lines off the whole site, and this was the
     *      one exception left standing - and is still told apart, by a ground and the weight;
     *  (b) the green strip is as wide as the CONTENT, not as the window: it used to sit on .catalogue-bar, which is
     *      the whole screen wide, while the cells inside stood in the frame's 1140 px.
     *
     * Both are what only a browser can answer: the first needs the computed style of a real link, the second the real
     * geometry at a width where 1140 px is narrower than the window.
     */
    public function test_the_cell_you_stand_in_has_no_line_and_the_green_is_as_wide_as_the_content(): void
    {
        $this->menuFixture();

        $this->browse(function (Browser $browser) {
            foreach ([[1600, 900], [1280, 800]] as [$width, $height]) {
                $this->viewport($browser, $width, $height);
                $browser->visit($this->base().'/category/mn-tents/')
                    ->assertVisible('.catalogue-bar a[aria-current="page"]');

                [[$line, $weight, $ground, $barGround, $strip, $frame, $viewport]] = $browser->script(<<<'JS'
                    const a = document.querySelector('.catalogue-bar a[aria-current="page"]');
                    const style = getComputedStyle(a);
                    const strip = document.querySelector('.catalogue-bar > ul').getBoundingClientRect();
                    const frame = document.querySelector('.frame').getBoundingClientRect();
                    return [style.textDecorationLine, style.fontWeight, style.backgroundColor,
                        getComputedStyle(document.querySelector('.catalogue-bar')).backgroundColor,
                        strip.width, frame.width, window.innerWidth];
                JS);

                $this->assertSame('none', $line, "the active cell carries no line at {$width} px (P-557's aim, now without an exception)");
                $this->assertSame('700', $weight, 'and is still told apart - by the weight');
                $this->assertSame('rgb(234, 243, 232)', $ground, 'and by a ground, the side catalogue\'s own');

                $this->assertSame('rgba(0, 0, 0, 0)', $barGround, 'the bar itself has no green: it would be as wide as the window');
                $this->assertLessThanOrEqual($frame + 0.5, $strip, "the green runs past the content at {$width} px: {$strip} against {$frame}");
                $this->assertLessThan($viewport, $strip, 'and it is narrower than the window, which is the whole point');
                $browser->screenshot("p576-bar-{$width}");
            }

            // The phone branch is a different bar (one row, the rest behind the dots): the ground and the mark hold there too.
            $this->viewport($browser, 375, 812);
            $browser->visit($this->base().'/category/mn-tents/');
            [[$line, $ground, $pageWidth, $viewport]] = $browser->script(<<<'JS'
                const a = document.querySelector('.catalogue-bar a[aria-current="page"]');
                const style = a === null ? {textDecorationLine: 'none', backgroundColor: 'none'} : getComputedStyle(a);
                return [style.textDecorationLine, style.backgroundColor, document.documentElement.scrollWidth, window.innerWidth];
            JS);
            $this->assertSame('none', $line, 'no line on a phone either');
            $this->assertSame('rgb(234, 243, 232)', $ground, 'the first cell of the phone row is the active one here');
            $this->assertLessThanOrEqual($viewport, $pageWidth, "the phone bar pushed the page sideways: {$pageWidth} px in {$viewport}");
            $browser->screenshot('p576-bar-375');
        });
    }

    public function test_at_375_px_the_page_stays_put_and_the_menu_can_be_used(): void
    {
        $this->menuFixture();
        $this->product('mn-prod');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit($this->base().'/product/mn-prod/')->assertVisible('.catalogue-bar a[href="/category/mn-tents/"]');

            [[$pageWidth, $viewport, $barRight]] = $browser->script(<<<'JS'
                const dots = document.querySelector('.catalogue-bar__more summary');
                dots.click();
                const list = document.querySelector('.catalogue-bar__more ul').getBoundingClientRect();
                return [document.documentElement.scrollWidth, window.innerWidth, list.right];
            JS);
            $this->assertSame(375, $viewport);
            $this->assertLessThanOrEqual($viewport, $pageWidth, "the page slides sideways: {$pageWidth} px in a {$viewport} px window");
            $this->assertLessThanOrEqual($viewport, $barRight + 0.5, 'the list behind the dots is cut off by the right edge of the screen');
            $browser->assertVisible('.catalogue-bar a[href="/category/remont-turisticheskogo-snaryazheniya/"]');

            $browser->scrollIntoView('.side__catalogue')->click('.side__catalogue details > summary > .side__toggle')
                ->assertVisible('.side__catalogue a[href="/category/mn-tent-2/"]')
                ->scrollIntoView('.side__blog')->assertVisible('.side__blog')->screenshot('storefront-menu-narrow');
            $this->assertLessThanOrEqual(375, $browser->script('return document.documentElement.scrollWidth')[0], 'opening the catalogue pushed the page sideways');

            // a link of the menu leads somewhere: the section's own page
            $browser->click('.side__catalogue a[href="/category/mn-tent-2/"]')->assertPathIs('/category/mn-tent-2/');
        });
    }

    /**
     * P-451 (returned 24.10): the bar on a phone is one row. Measured on the shop's own five roots (the long names are the point: with one short
     * name the bar was one line in the test and five on the live page, 228 px at 375). All of them stay reachable: the dots open the others as a list.
     */
    public function test_on_a_phone_the_bar_is_one_row_and_the_dots_open_every_other_root(): void
    {
        $roots = array_keys($this->realCatalogue());
        // P-558: the bar's order puts the repair 4th, as the live site does
        $repair = array_pop($roots);
        array_splice($roots, 3, 0, [$repair]);
        $this->product('mn-prod');

        $this->browse(function (Browser $browser) use ($roots) {
            $this->viewport($browser, 375, 812);
            $browser->visit($this->base().'/product/mn-prod/')->assertPresent('.catalogue-bar');

            $measure = <<<'JS'
                const bar = document.querySelector('.catalogue-bar');
                const visible = [...bar.querySelectorAll('a')].filter(a => a.checkVisibility()).map(a => a.getAttribute('href'));
                const dots = document.querySelector('.catalogue-bar__more summary').getBoundingClientRect();
                return [{height: Math.round(bar.getBoundingClientRect().height), visible: visible, scroll: document.documentElement.scrollWidth, dotsInside: dots.right <= window.innerWidth && dots.left >= 0}];
            JS;
            $closed = $browser->script($measure)[0][0];
            fwrite(STDERR, sprintf("\nP-451 phone bar, closed: %d px high, %d links to be seen: %s\n", $closed['height'], count($closed['visible']), json_encode($closed['visible'])));
            $browser->screenshot('p451-bar-375-closed');

            $this->assertLessThanOrEqual(40, $closed['height'], 'one row, not a line per root');
            $this->assertSame(["/category/{$roots[0]}/"], $closed['visible'], 'what fits is shown: the first root');
            $this->assertTrue($closed['dotsInside'], 'the dots are inside the screen');
            $this->assertLessThanOrEqual(375, $closed['scroll'], 'the page does not slide sideways');

            $browser->click('.catalogue-bar__more summary');
            $open = $browser->script($measure)[0][0];
            $this->assertSame(array_map(fn ($slug) => "/category/{$slug}/", $roots), $open['visible'], 'the dots open the other four, and all five are reachable, in the order of the bar (the repair fourth)');
            $this->assertLessThanOrEqual(375, $open['scroll']);
            $browser->screenshot('p451-bar-375-open');

            $browser->click('.catalogue-bar__more summary');
            $this->assertSame(1, count($browser->script($measure)[0][0]['visible']), 'the dots close it again');

            // a wider screen is the bar as before: every root of the bar in one line, the repair its 4th cell
            $this->viewport($browser, 1280, 800);
            $wide = $browser->script($measure)[0][0];
            $this->assertCount(4, $wide['visible'], 'on a desktop the bar shows four roots');
            // P-558: the cells are ONE row at 1280 (a wrapped bar was 2 rows, ~91 px; one row of cells is ~40 px)
            $need = $browser->script("const ul = document.querySelector('.catalogue-bar > ul'); ul.style.flexWrap = 'nowrap'; [...ul.children].forEach(li => li.style.flex = 'none'); const w = [...ul.children].reduce((n, li) => n + li.getBoundingClientRect().width, 0); ul.style.flexWrap = ''; [...ul.children].forEach(li => li.style.flex = ''); return [{need: Math.round(w), room: Math.round(ul.clientWidth - 32)}];")[0][0];
            fwrite(STDERR, sprintf("\nP-558 bar of cells at 1280: the cells need %d px, the row has %d px\n", $need['need'], $need['room']));
            $this->assertLessThanOrEqual(48, $wide['height'], 'at 1280 px the bar of cells stays in one row');
            $browser->screenshot('p451-bar-1280');
        });
    }

    public function test_the_catalogue_beside_the_page_opens_the_visitors_branch_and_shows_where_he_stands(): void
    {
        $roots = array_keys($this->realCatalogue());
        $tourist = $roots[0];

        $this->browse(function (Browser $browser) use ($roots, $tourist) {
            $this->viewport($browser, 1280, 900);
            $browser->visit($this->base()."/category/{$tourist}-3/")->assertPresent('.side__catalogue');

            // markup as the browser holds it: the details that are open, and the page that is marked
            [$open, $current] = $browser->script(<<<'JS'
                return [[...document.querySelectorAll('.side__catalogue details[open] > summary > a')].map(a => a.getAttribute('href')), [...document.querySelectorAll('.side__catalogue [aria-current="page"]')].map(a => a.getAttribute('href'))];
            JS)[0];
            $this->assertSame(["/category/{$tourist}/"], $open, 'the root of the branch is open and nothing else is');
            $this->assertSame(["/category/{$tourist}-3/"], $current);
            $browser->assertVisible(".side__catalogue a[href=\"/category/{$tourist}-3/\"]")->assertMissing(".side__catalogue a[href=\"/category/{$roots[1]}-1/\"]");

            $style = <<<'JS'
                const pick = href => { const a = document.querySelector('.side__catalogue a[href="' + href + '"]'); const c = getComputedStyle(a); return {line: c.textDecorationLine, weight: c.fontWeight, border: c.borderLeftWidth, background: c.backgroundColor, current: a.getAttribute('aria-current')}; };
                return arguments[0].map(pick);
            JS;
            $hrefs = ["/category/{$roots[1]}/", "/category/{$tourist}-1/", "/category/{$tourist}-3/"];
            $at = fn () => $browser->driver->executeScript($style, [$hrefs]);

            // at rest: the section (a summary link), a leaf and the current leaf - none of them underlined
            [$section, $leaf, $here] = $at();
            $this->assertSame('none', $section['line'], 'a section: no line at rest');
            $this->assertSame('none', $leaf['line'], 'a leaf: no line at rest (the browser gave it one before)');
            $this->assertSame('none', $here['line']);
            // the page the visitor stands on is not told by colour alone: a bar at the edge, a ground and a heavier weight, and the attribute
            $this->assertSame('page', $here['current']);
            $this->assertSame('3px', $here['border']);
            $this->assertSame('0px', $leaf['border']);
            $this->assertGreaterThan((int) $leaf['weight'], (int) $here['weight']);
            $this->assertNotSame($leaf['background'], $here['background']);

            // on hover - no line at either level (P-473, the owner's decision: a line on hover said nothing; the hover answers in colour)
            $browser->mouseover(".side__catalogue a[href=\"{$hrefs[0]}\"]");
            $this->assertSame('none', $at()[0]['line'], 'a section on hover: no line (P-473)');
            $browser->mouseover(".side__catalogue a[href=\"{$hrefs[1]}\"]");
            [$sectionAway, $leafHover] = $at();
            $this->assertSame('none', $sectionAway['line'], 'and loses it when the pointer leaves');
            $this->assertSame('none', $leafHover['line'], 'a leaf on hover: no line (P-473)');

            // on focus from the keyboard: no line (P-473) - the focus is told by the ring (a:focus-visible, 2px solid), which is kept (outline-style not none)
            $browser->script("document.querySelector('.side__catalogue a[href=\"/category/{$tourist}-1/\"]').focus();");
            $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::TAB);
            [$focused] = $browser->script("const a = document.activeElement; const c = getComputedStyle(a); return [{href: a.getAttribute('href'), line: c.textDecorationLine, outline: c.outlineStyle, width: c.outlineWidth}];")[0];
            $this->assertSame("/category/{$tourist}-2/", $focused['href'], 'the next leaf has the keyboard focus');
            $this->assertSame('none', $focused['line'], 'the focused leaf has no line (P-473); the ring below is its mark');
            $this->assertNotSame('none', $focused['outline'], 'and keeps its focus ring');
            $this->assertNotSame('0px', $focused['width']);
            $this->assertSame('2px', $focused['width'], 'the ring is the 2px of a:focus-visible, now the only mark of the focus (P-473)');
            $browser->screenshot('p451-side-1280-branch');

            // the same on a phone: the branch is open there too, below the page
            $this->viewport($browser, 375, 812);
            $browser->scrollIntoView('.side__catalogue')->screenshot('p451-side-375-branch');
            $this->assertLessThanOrEqual(375, $browser->script('return document.documentElement.scrollWidth')[0]);
        });
    }
}
