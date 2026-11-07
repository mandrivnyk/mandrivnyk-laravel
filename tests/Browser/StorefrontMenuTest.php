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
 * P-626: the cart wears the SOLAR theme from that card on, as the home, the category and the product
 * already do, so the page read here for the STOREFRONT's frame is `/favourites/` - one that still
 * wears it, needs no fixture and is not rate-limited (the sign-in page is, and twenty guards knocking
 * on it turned the browser suite red with 429s). The frame is leaving the site page by page; when the last one goes,
 * these claims go with it rather than being pointed at a fourth page.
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
            $browser->visit($this->base().'/favourites/')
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
                ->click('.side__catalogue details > summary.side__toggle')
                ->assertVisible('.side__catalogue a[href="/category/mn-tent-2/"]')
                ->assertMissing('.side__catalogue a[href="/category/mn-tent-2-light/"]')
                ->click('.side__catalogue details details > summary.side__toggle')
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
     * P-581 (01.11), which took over P-576's half of this: the bar wears production's colours, and «where you stand» is
     * said by the SAME green, darker - not by a line (P-557 took those off the site), not by the pale patch P-576 put
     * here for one night, and with no yellow in any state.
     *
     * The numbers are production's own, from the scheme the live site serves (`themes/green1/theme.css`,
     * `.h_menu2.menu_color`): the strip is a gradient #48943f -> #36702f over a #3f8237 fallback, hover is a white veil
     * of .08 and the active cell a black veil of .2 (site.css:1667, :1739). The owner measured the active cell from a
     * render as #3a7632 -> #2b5a26; that pair is exactly .8 of the gradient, so this asserts the veil itself.
     *
     * Only a browser can answer it: these are computed styles of real links in real states, and the strip's geometry at
     * a width where the frame (1280, P-580) is narrower than the window.
     */
    public function test_the_bar_wears_productions_greens_and_the_cell_you_stand_in_is_the_darker_one(): void
    {
        $this->menuFixture();

        $this->browse(function (Browser $browser) {
            foreach ([[1600, 900], [1280, 800]] as [$width, $height]) {
                $this->viewport($browser, $width, $height);
                $browser->visit($this->base().'/favourites/')->assertVisible('.catalogue-bar a');
                // P-620: the bar marks a cell only on a CATEGORY page (`layouts/app` passes the slug there and
                // nowhere else), and category pages wear the owner's solar theme from this card on - so no page
                // of the site marks a cell in this bar any more. The RULE is still the subject here, and the bar
                // still stands on every `layouts/app` page, so the attribute is put on a cell and Chrome asked
                // what it then paints. «Where the visitor stands» as a PAGE claim moved to the solar column -
                // test_the_catalogue_beside_the_page_opens_the_visitors_branch_and_shows_where_he_stands.
                $browser->script('document.querySelector(\'.catalogue-bar a\').setAttribute(\'aria-current\', \'page\');');
                $browser->assertVisible('.catalogue-bar a[aria-current="page"]');

                [[$line, $active, $activeText, $bar, $gradient, $green, $cells, $body]] = $browser->script(<<<'JS'
                    const a = document.querySelector('.catalogue-bar a[aria-current="page"]');
                    const style = getComputedStyle(a);
                    const bar = getComputedStyle(document.querySelector('.catalogue-bar'));
                    return [style.textDecorationLine, style.backgroundColor, style.color,
                        bar.backgroundColor, bar.backgroundImage,
                        // the green is the BAR's; the cells stand in the narrower row inside it
                        Math.round(document.querySelector('.catalogue-bar').getBoundingClientRect().width),
                        Math.round(document.querySelector('.catalogue-bar > ul').getBoundingClientRect().width),
                        Math.round(document.body.getBoundingClientRect().width)];
                JS);

                $this->assertSame('none', $line, "the active cell carries no line at {$width} px");
                $this->assertSame('rgba(0, 0, 0, 0.2)', $active, 'it is the same green, darker: production\'s own veil');
                $this->assertSame('rgb(255, 255, 255)', $activeText, 'and its text stays white');

                $this->assertSame('rgb(63, 130, 55)', $bar, 'the strip keeps #3f8237 as the fallback under the gradient');
                $this->assertStringContainsString('linear-gradient', $gradient, 'and carries the gradient itself, not a flat fill');
                $this->assertStringContainsString('rgb(72, 148, 63)', $gradient, 'top #48943f');
                $this->assertStringContainsString('rgb(54, 112, 47)', $gradient, 'bottom #36702f');

                // P-581 undid P-576's narrowing: the green is the whole strip, as wide as the frame (P-580); the CELLS
                // sit in the content width inside it, which is what production does too.
                $this->assertSame($body, $green, "the green spans the frame at {$width} px");
                $this->assertSame(1170, $cells, 'and the cells stand in production\'s content width inside it');

                // Not one yellow anywhere in the bar, at rest, on hover or on focus.
                $yellow = $browser->script(<<<'JS'
                    const seen = [];
                    for (const a of document.querySelectorAll('.catalogue-bar a, .catalogue-bar summary')) {
                        const s = getComputedStyle(a);
                        seen.push(s.color, s.backgroundColor, s.outlineColor);
                    }
                    return seen.filter(v => /236, 100|221, 47|200, 8/.test(v));
                JS)[0];
                $this->assertSame([], $yellow, 'a yellow is left in the bar: '.json_encode($yellow));
                $browser->screenshot("p581-bar-{$width}");
            }

            // The phone branch is a different bar (one row, the rest behind the dots): production drops the gradient
            // there and keeps the flat colour, and the active cell is still the darker one.
            $this->viewport($browser, 375, 812);
            $browser->visit($this->base().'/favourites/');
            $browser->script('document.querySelector(\'.catalogue-bar a\').setAttribute(\'aria-current\', \'page\');');
            [[$line, $active, $gradient, $pageWidth, $viewport]] = $browser->script(<<<'JS'
                const a = document.querySelector('.catalogue-bar a[aria-current="page"]');
                const style = getComputedStyle(a);
                return [style.textDecorationLine, style.backgroundColor,
                    getComputedStyle(document.querySelector('.catalogue-bar')).backgroundImage,
                    document.documentElement.scrollWidth, window.innerWidth];
            JS);
            $this->assertSame('none', $line, 'no line on a phone either');
            $this->assertSame('rgba(0, 0, 0, 0.2)', $active, 'the same darker green marks the row you stand on');
            $this->assertSame('none', $gradient, 'and the gradient is dropped, as production drops it under 767 px');
            $this->assertLessThanOrEqual($viewport, $pageWidth, "the phone bar pushed the page sideways: {$pageWidth} px in {$viewport}");
            $browser->screenshot('p581-bar-375');
        });
    }

    /**
     * P-582: the submenu of sub-sections, which only a browser can answer for - it is opened by hover and by keyboard
     * focus, and neither is in the markup. Legacy opens the same layer on hover; we had the sub-sections only in the
     * side catalogue, and only under the branch the visitor already stood in.
     */
    public function test_hover_and_the_keyboard_open_the_submenu_and_it_stays_inside_the_frame(): void
    {
        $this->menuFixture();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 900);
            $browser->visit($this->base().'/favourites/')->assertPresent('.catalogue-bar__has-sub');

            // At rest it is not drawn at all.
            $this->assertSame('none', $browser->script("return getComputedStyle(document.querySelector('.catalogue-bar__sub')).display;")[0]);
            $this->assertFalse($browser->script("return document.querySelector('.catalogue-bar__sub a').getBoundingClientRect().height > 0;")[0]);

            // Hover: the real pointer over the cell.
            $browser->mouseover('.catalogue-bar__has-sub > a');
            [[$display, $links, $top, $cellBottom, $right, $frameRight]] = $browser->script(<<<'JS'
                const sub = document.querySelector('.catalogue-bar__has-sub > .catalogue-bar__sub');
                const box = sub.getBoundingClientRect();
                const cell = document.querySelector('.catalogue-bar__has-sub > a').getBoundingClientRect();
                const body = document.body.getBoundingClientRect();
                return [getComputedStyle(sub).display,
                    [...sub.querySelectorAll('a')].filter(a => a.getBoundingClientRect().height > 0).map(a => a.getAttribute('href')),
                    Math.round(box.top), Math.round(cell.bottom), Math.round(box.right), Math.round(body.right)];
            JS);

            $this->assertSame('block', $display, 'hover opens the submenu');
            $this->assertNotEmpty($links, 'and its links are really drawn');
            $this->assertSame($cellBottom, $top, 'it hangs right under its cell');
            $this->assertLessThanOrEqual($frameRight, $right, 'and stays inside the frame, not cut off by it');
            $browser->screenshot('p582-submenu-hover');

            // The keyboard: focus the cell's link and the layer opens for it too (`:focus-within`), so Tab can walk in.
            $browser->script("document.querySelector('.catalogue-bar__has-sub > a').focus();");
            $this->assertSame('block', $browser->script("return getComputedStyle(document.querySelector('.catalogue-bar__has-sub > .catalogue-bar__sub')).display;")[0], 'keyboard focus opens it');
            $browser->script("document.querySelector('.catalogue-bar__has-sub .catalogue-bar__sub a').focus();");
            $this->assertSame('block', $browser->script("return getComputedStyle(document.querySelector('.catalogue-bar__has-sub > .catalogue-bar__sub')).display;")[0], 'and it stays open while the keyboard is inside it');
            $this->assertTrue($browser->script("return document.activeElement.closest('.catalogue-bar__sub') !== null;")[0], 'the focus really is on a link of the submenu');

            // A link of the submenu goes where it says.
            $href = $browser->script("return document.querySelector('.catalogue-bar__has-sub .catalogue-bar__sub a').getAttribute('href');")[0];
            $browser->visit($this->base().$href)->assertPathIs($href);
        });
    }

    /**
     * P-602: on a phone there is ONE catalogue and it is the accordion, at the top. The bar of P-582 is not drawn
     * at all under 900 px - until this card both were on the page, the bar under the header and the accordion
     * twenty thousand pixels down, where the column stacks; the owner saw the first and said nothing had changed.
     *
     * This test used to measure the bar's phone shape (one row, the dots bringing the rest as a list). That shape
     * is not reachable on a phone any more, so what is asked is the new truth: the bar is gone, the accordion
     * stands ABOVE the content, and the wide screen still has its bar.
     */
    public function test_on_a_phone_the_bar_is_gone_and_the_catalogue_stands_above_the_content(): void
    {
        $this->menuFixture();
        $this->product('mn-prod');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit($this->base().'/favourites/');

            [[$bar, $barSeen, $catalogueTop, $mainTop, $catalogues, $page, $viewport]] = $browser->script(<<<'JS'
                const bar = document.querySelector('.catalogue-bar');
                const side = document.querySelector('.side__catalogue');
                return [getComputedStyle(bar).display, bar.checkVisibility(),
                    Math.round(side.getBoundingClientRect().top + window.scrollY),
                    Math.round(document.querySelector('.frame > main').getBoundingClientRect().top + window.scrollY),
                    [...document.querySelectorAll('.catalogue-bar, .side__catalogue')].filter(n => n.checkVisibility()).length,
                    document.documentElement.scrollWidth, window.innerWidth];
            JS);

            $this->assertSame('none', $bar, 'the bar of P-582 is still drawn on a phone: two catalogues on one width');
            $this->assertFalse($barSeen);
            $this->assertLessThan($mainTop, $catalogueTop, 'the catalogue is under the content, where the owner never found it');
            $this->assertSame(1, $catalogues, 'exactly one catalogue is shown on a phone');
            $this->assertLessThanOrEqual($viewport, $page);
            $browser->screenshot('p602-one-catalogue-375');

            // 768 px is the gap the two breakpoints used to leave: the bar folded itself at 700, the accordion
            // began at 899, and in between a visitor got the wide bar on a narrow screen.
            $this->viewport($browser, 768, 900);
            $browser->visit($this->base().'/favourites/');
            [[$barAt768, $cataloguesAt768]] = $browser->script(<<<'JS'
                return [getComputedStyle(document.querySelector('.catalogue-bar')).display,
                    [...document.querySelectorAll('.catalogue-bar, .side__catalogue')].filter(n => n.checkVisibility()).length];
            JS);
            $this->assertSame('none', $barAt768, 'the hole between 701 and 899 px is back');
            $this->assertSame(1, $cataloguesAt768);

            // And the wide screen keeps the bar it always had.
            $this->viewport($browser, 1280, 800);
            $browser->visit($this->base().'/favourites/');
            [[$barWide, $cataloguesWide]] = $browser->script(<<<'JS'
                return [getComputedStyle(document.querySelector('.catalogue-bar')).display,
                    [...document.querySelectorAll('.catalogue-bar, .side__catalogue')].filter(n => n.checkVisibility()).length];
            JS);
            $this->assertNotSame('none', $barWide, 'the desktop bar is not to move (P-582)');
            $this->assertSame(2, $cataloguesWide, 'beside the content the column stands as well, as it always did');
        });
    }

    public function test_at_375_px_the_page_stays_put_and_the_menu_can_be_used(): void
    {
        $this->menuFixture();
        $this->product('mn-prod');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit($this->base().'/favourites/')->assertMissing('.catalogue-bar a[href="/category/mn-tents/"]');

            [[$pageWidth, $viewport]] = $browser->script(<<<'JS'
                return [document.documentElement.scrollWidth, window.innerWidth];
            JS);
            $this->assertSame(375, $viewport);
            $this->assertLessThanOrEqual($viewport, $pageWidth, "the page slides sideways: {$pageWidth} px in a {$viewport} px window");

            // P-598 + P-602: on a phone the catalogue is the accordion at the TOP, and it is the only one there -
            // the bar of P-582 is not drawn at all under 900 px. The way in starts at the button, and a root
            // still opens its own sub-sections afterwards.
            $browser->scrollIntoView('.side__catalogue')->click('.side__fold')
                ->click('.side__catalogue details > summary.side__toggle')
                ->assertVisible('.side__catalogue a[href="/category/mn-tent-2/"]')
                ->scrollIntoView('.side__blog')->assertVisible('.side__blog')->screenshot('storefront-menu-narrow');
            $this->assertLessThanOrEqual(375, $browser->script('return document.documentElement.scrollWidth')[0], 'opening the catalogue pushed the page sideways');

            // a link of the menu leads somewhere: the section's own page
            $browser->click('.side__catalogue a[href="/category/mn-tent-2/"]')->assertPathIs('/category/mn-tent-2/');
        });
    }

    /**
     * P-451 (returned 24.10): the bar on a phone was one row, and the dots brought the rest. P-602 (02.11) took the
     * bar off the phone altogether - one catalogue there, the accordion at the top - so what is measured here now
     * is the DESKTOP bar: four roots in a line, the repair fourth, the dots opening the rest. The phone's own
     * question is answered next door, in `test_on_a_phone_the_bar_is_gone_and_the_catalogue_stands_above_the_content`.
     */
    public function test_on_a_wide_screen_the_bar_is_one_row_and_the_dots_open_every_other_root(): void
    {
        $roots = array_keys($this->realCatalogue());
        // P-558: the bar's order puts the repair 4th, as the live site does
        $repair = array_pop($roots);
        array_splice($roots, 3, 0, [$repair]);
        $this->product('mn-prod');

        $this->browse(function (Browser $browser) use ($roots) {
            // 1280: the desktop the bar is measured on (P-558). Under 900 it is not drawn at all any more (P-602),
            // so the phone no longer answers this question; at 1024 the five long roots wrap into two rows, which
            // is the bar's own old behaviour and not this card's business.
            $this->viewport($browser, 1280, 812);
            $browser->visit($this->base().'/favourites/')->assertPresent('.catalogue-bar');

            $measure = <<<'JS'
                const bar = document.querySelector('.catalogue-bar');
                // The ROOTS of the bar: its cells and the ones behind the dots. Since P-582 the bar also holds the
                // sub-sections of each cell, and this test is about the roots - what fits, what the dots bring back.
                const visible = [...bar.querySelectorAll('a')]
                    .filter(a => a.closest('.catalogue-bar__sub') === null)
                    .filter(a => a.checkVisibility()).map(a => a.getAttribute('href'));
                const dots = document.querySelector('.catalogue-bar__more summary').getBoundingClientRect();
                return [{height: Math.round(bar.getBoundingClientRect().height), visible: visible, scroll: document.documentElement.scrollWidth, dotsInside: dots.right <= window.innerWidth && dots.left >= 0}];
            JS;
            $closed = $browser->script($measure)[0][0];
            fwrite(STDERR, sprintf("\nP-451 bar at 1280, closed: %d px high, %d links to be seen: %s\n", $closed['height'], count($closed['visible']), json_encode($closed['visible'])));
            $browser->screenshot('p451-bar-1280-closed');

            $this->assertLessThanOrEqual(48, $closed['height'], 'one row, not a line per root');
            $this->assertNotEmpty($closed['visible'], 'what fits is shown');
            $this->assertNotSame(count($roots), count($closed['visible']), 'not every root fits at once: the dots have something to hold');
            $this->assertTrue($closed['dotsInside'], 'the dots are inside the screen');
            $this->assertLessThanOrEqual(1280, $closed['scroll'], 'the page does not slide sideways');

            $browser->click('.catalogue-bar__more summary');
            $open = $browser->script($measure)[0][0];
            $this->assertSame(array_map(fn ($slug) => "/category/{$slug}/", $roots), $open['visible'], 'the dots open the rest, and all five are reachable, in the order of the bar (the repair fourth)');
            $this->assertLessThanOrEqual(1280, $open['scroll']);
            $browser->screenshot('p451-bar-1280-open');

            $browser->click('.catalogue-bar__more summary');
            $this->assertLessThan(count($roots), count($browser->script($measure)[0][0]['visible']), 'the dots close it again');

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
            // P-620: «where he stands» is known to a CATEGORY page alone, and those wear the owner's SOLAR
            // theme now - its side catalogue is `.ct-catalog` and keeps the SHAPE of P-600 (the name beside
            // the details, the sign inside it). What moved is the class; what is asked is the same.
            $browser->visit($this->base()."/category/{$tourist}-3/")->assertPresent('.ct-catalog');

            // markup as the browser holds it: the details that are open, and the page that is marked
            [$open, $current] = $browser->script(<<<'JS'
                // P-632 (second review): the name of a branch lives inside `.ct-row` beside the details, not
                // directly before them - the pill of the current section has to stop at the line, and an
                // element is what stops it. The SHAPE the claim is about (the name beside the details, the
                // sign inside them) did not move; the walk reaches one level further in to find the link.
                const nameOf = el => el && (el.matches('a') ? el : el.querySelector('a'));
                return [[...document.querySelectorAll('.ct-catalog details[open]')].map(d => nameOf(d.previousElementSibling)).filter(Boolean).map(a => a.getAttribute('href')), [...document.querySelectorAll('.ct-catalog [aria-current="page"]')].map(a => a.getAttribute('href'))];
            JS)[0];
            $this->assertSame(["/category/{$tourist}/"], $open, 'the root of the branch is open and nothing else is');
            $this->assertSame(["/category/{$tourist}-3/"], $current);
            $browser->assertVisible(".ct-catalog a[href=\"/category/{$tourist}-3/\"]")->assertMissing(".ct-catalog a[href=\"/category/{$roots[1]}-1/\"]");

            $style = <<<'JS'
                // The GROUND of the current page moved with the same card: it is painted on `.ct-row`, so
                // that a branch's children stay outside it. The claim below is unchanged - two signals, not
                // colour alone - and it is read where the ground now is.
                const pick = href => { const a = document.querySelector('.ct-catalog a[href="' + href + '"]'); const c = getComputedStyle(a); const row = a.closest('.ct-row') || a; return {line: c.textDecorationLine, weight: c.fontWeight, border: c.borderLeftWidth, background: getComputedStyle(row).backgroundColor, current: a.getAttribute('aria-current')}; };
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
            // P-582's claim, kept and told of the theme that draws it now: the page a visitor stands on is
            // NOT said by colour alone. The storefront's column said it with a bar at the edge; the solar one
            // says it with a ground and a heavier weight - two signals either way, and the attribute besides.
            $this->assertSame('page', $here['current']);
            $this->assertGreaterThan((int) $leaf['weight'], (int) $here['weight']);
            $this->assertNotSame($leaf['background'], $here['background']);

            // on hover - no line at either level (P-473, the owner's decision: a line on hover said nothing; the hover answers in colour)
            $browser->mouseover(".ct-catalog a[href=\"{$hrefs[0]}\"]");
            $this->assertSame('none', $at()[0]['line'], 'a section on hover: no line (P-473)');
            $browser->mouseover(".ct-catalog a[href=\"{$hrefs[1]}\"]");
            [$sectionAway, $leafHover] = $at();
            $this->assertSame('none', $sectionAway['line'], 'and loses it when the pointer leaves');
            $this->assertSame('none', $leafHover['line'], 'a leaf on hover: no line (P-473)');

            // on focus from the keyboard: no line (P-473) - the focus is told by the ring (a:focus-visible, 2px solid), which is kept (outline-style not none)
            $browser->script("document.querySelector('.ct-catalog a[href=\"/category/{$tourist}-1/\"]').focus();");
            $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::TAB);
            [$focused] = $browser->script("const a = document.activeElement; const c = getComputedStyle(a); return [{href: a.getAttribute('href'), line: c.textDecorationLine, outline: c.outlineStyle, width: c.outlineWidth}];")[0];
            $this->assertSame("/category/{$tourist}-2/", $focused['href'], 'the next leaf has the keyboard focus');
            $this->assertSame('none', $focused['line'], 'the focused leaf has no line (P-473); the ring below is its mark');
            $this->assertNotSame('none', $focused['outline'], 'and keeps its focus ring');
            $this->assertNotSame('0px', $focused['width']);
            $this->assertSame('2px', $focused['width'], 'the ring is the 2px of a:focus-visible, now the only mark of the focus (P-473)');
            $browser->screenshot('p451-side-1280-branch');

            // P-620: on a phone the SOLAR catalogue is a `<details>` that category-nav.js closes on arrival -
            // the same «one tap away» P-598 asked for, by a different means (the kit's, and no `.side__fold`).
            // Loaded AT phone width, because that is what a phone does: category-nav.js sets the first state
            // once, when the page arrives, and deliberately does not reopen a disclosure on a later resize.
            $this->viewport($browser, 375, 812);
            $browser->visit($this->base()."/category/{$tourist}-3/")->assertPresent('.ct-catalog');
            $browser->scrollIntoView('.ct-catalog')->assertVisible('.ct-catalog > summary')->screenshot('p451-side-375-branch');
            $this->assertFalse($browser->script('return document.querySelector(".ct-catalog").open')[0], 'the catalogue arrives folded on a phone');
            $this->assertLessThanOrEqual(375, $browser->script('return document.documentElement.scrollWidth')[0]);
        });
    }
}
