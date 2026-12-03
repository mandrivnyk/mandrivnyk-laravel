<?php

namespace Tests\Browser;

use App\Modules\Content\Models\Blog;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-473: the line under a link says "this is a link" or "you are here"; where it said neither it is gone. In a real Chrome, because a line
 * is a computed style and no test that reads the stylesheet sees the rule that wins.
 *
 * Gone: the trail's links on hover, and the language switch's other language at rest (the browser gave it a line because no rule said otherwise).
 * The side catalogue (hover and keyboard focus) is pinned in StorefrontMenuTest, beside its focus ring. P-557 (owner 29.10) then took the line off the
 * links inside a text too: see test_a_link_inside_a_text_has_no_line_but_is_heavier_than_the_words_around_it, which replaces the P-473 one.
 * P-626: the cart wears the SOLAR theme from that card on, as the home, the category and the product
 * already do, so the page read here for the STOREFRONT's frame is `/favourites/` - one that still
 * wears it, needs no fixture and is not rate-limited (the sign-in page is, and twenty guards knocking
 * on it turned the browser suite red with 429s). The frame is leaving the site page by page; when the last one goes,
 * these claims go with it rather than being pointed at a fourth page.
 */
class UnderlinesTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function at8000(string $path): string
    {
        return 'http://'.config('sites.prokat.host').':8000'.$path;
    }

    private function tree(): void
    {
        $top = $this->category('p473-top', uk: 'Прокат туристичного спорядження');
        $leaf = $this->category('p473-leaf', uk: '3-м намети');
        $leaf->update(['parent_id' => $top->id]);
        $product = $this->product('p473-tent', uk: 'Прокат тримісного намету');
        $product->categories()->attach($leaf->id);
        $product->update(['catalogue_category_id' => $leaf->id]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
    }

    /** The computed line, colour and focus ring of the first link that is really drawn under the selector. */
    private function read(Browser $browser, string $selector): array
    {
        return $browser->driver->executeScript(<<<'JS'
            const a = [...document.querySelectorAll(arguments[0])].find(a => a.getBoundingClientRect().height > 0);
            const c = getComputedStyle(a);
            return [{href: a.getAttribute('href'), line: c.textDecorationLine, color: c.color, outline: c.outlineStyle, width: c.outlineWidth}];
        JS, [$selector])[0];
    }

    /**
     * P-651 (03.12) moved the crumb this reads: the page itself is no longer printed, so the link one level
     * up - the only one a phone draws - is `:last-child`, not `:nth-last-child(2)`. With the old selector
     * the probe found no DRAWN link at 375 px and died inside `getComputedStyle`, which is how the change
     * announced itself.
     */
    public function test_the_trail_and_the_language_switch_carry_no_line_and_the_trail_still_answers_in_colour(): void
    {
        $this->tree();

        $this->browse(function (Browser $browser) {
            foreach ([[1280, 900], [375, 812]] as [$width, $height]) {
                $this->viewport($browser, $width, $height);
                $browser->visit($this->at8000('/product/p473-tent/'))->assertPresent('nav.trail');

                $rest = $this->read($browser, 'nav.trail li:last-child a');
                $browser->mouseover('nav.trail li:last-child a');
                $hover = $this->read($browser, 'nav.trail li:last-child a');
                $this->assertSame('none', $rest['line'], "the trail at {$width} px: no line at rest");
                $this->assertSame('none', $hover['line'], "the trail at {$width} px: no line on hover either (P-473)");
                $this->assertNotSame($rest['color'], $hover['color'], "the trail at {$width} px: the hover still answers, in colour");

                // P-623: the trail lives on the pages that wear the owner's SOLAR theme (the category and the
                // product), and the language switch with a `<span>` for the current one lives on the pages
                // that still wear the storefront's header. Two claims, two pages, both read.
                $browser->visit($this->at8000('/favourites/'))->assertPresent('header nav[aria-label="language"]');
                $other = $this->read($browser, 'header nav[aria-label="language"] a[hreflang]');
                $this->assertSame('none', $other['line'], "the other language at {$width} px: a control, no line the browser gave by default (P-473)");
                $span = $browser->script('const s = document.querySelector(\'header nav[aria-label="language"] span\'); return [getComputedStyle(s).fontWeight, getComputedStyle(s).color];')[0];
                $this->assertSame('600', $span[0], 'the current language stays heavier, which is how it is told from the other one');
                $this->assertNotSame($span[1], $other['color'], 'and in another colour');
                $browser->screenshot("p473-trail-language-{$width}");
            }
        });
    }

    /** P-473, owner 26.10: the whole header, not only the language switch. The count is read from the page, and what is kept is read beside it. */
    public function test_not_one_link_in_the_header_carries_a_line_while_the_way_out_still_does(): void
    {
        $this->tree();

        $this->browse(function (Browser $browser) {
            foreach ([[1280, 900], [375, 812]] as [$width, $height]) {
                $this->viewport($browser, $width, $height);
                $browser->visit($this->at8000('/favourites/'))->assertPresent('header nav[aria-label="account"]');

                [$drawn, $lined] = $browser->driver->executeScript(<<<'JS'
                    const links = [...document.querySelectorAll('header a')].filter(a => a.getBoundingClientRect().height > 0);
                    return [links.length, links.filter(a => getComputedStyle(a).textDecorationLine !== 'none').length];
                JS);
                $this->assertGreaterThanOrEqual(7, $drawn, "the scan found the header at {$width} px");
                $this->assertSame(0, $lined, "no link of the header carries a line at {$width} px (P-473, owner 26.10)");

                // The way out is a BUTTON, so a rule about `a` cannot reach it - injected here the way a text link is injected below.
                $line = $browser->script(<<<'JS'
                    const b = document.createElement('button');
                    b.textContent = 'x';
                    document.querySelector('header nav[aria-label="account"]').appendChild(b);
                    const line = getComputedStyle(b).textDecorationLine;
                    b.remove();
                    return line;
                JS)[0];
                $this->assertSame('underline', $line, "the way out keeps its declared line at {$width} px: it is all that says the button behaves like a link");
                $browser->screenshot("p473-header-{$width}");
            }
        });
    }

    /**
     * P-557, OWNER'S DECISION 29.10 ("take the underline of the links off the whole site, for every state of a link"): this REPLACES what
     * P-473 (26.10) pinned here under the name test_a_link_inside_a_text_keeps_its_line - that a bare link in a text is underlined.
     * It is not underlined any more. What tells it from the words around it is the WEIGHT (600 against 400), a mark that is not colour,
     * because the colour alone is 2.46 : 1 against the text (#2e7d32 on #333333; the floor is 3 : 1).
     */
    public function test_a_link_inside_a_text_has_no_line_but_is_heavier_than_the_words_around_it(): void
    {
        $this->tree();
        $this->aPost();

        $this->browse(function (Browser $browser) {
            foreach ([[1280, 900], [375, 812]] as [$width, $height]) {
                $this->viewport($browser, $width, $height);
                $browser->visit($this->at8000('/favourites/'));
                // injected, the way P-473 injected it: a bare link in a paragraph of the page body
                [$line, $weight, $around] = $browser->script(<<<'JS'
                    const p = document.createElement('p'); p.textContent = 'words ';
                    const a = document.createElement('a'); a.href = '/x/'; a.textContent = 'x'; p.appendChild(a);
                    document.querySelector('main').appendChild(p);
                    return [getComputedStyle(a).textDecorationLine, getComputedStyle(a).fontWeight, getComputedStyle(p).fontWeight];
                JS)[0];
                $this->assertSame('none', $line, "a link in a paragraph has no line at {$width} px (P-557)");
                $this->assertSame('600', $weight, 'and is told from the words by the weight, not by the colour alone');
                $this->assertSame('400', $around);

                // the stored html of a post: the real place of a link among words
                $browser->visit($this->at8000('/turistichniy-prokat-mandrivnyk/p557-post/'));
                $post = $this->read($browser, '.text p a');
                $this->assertSame('none', $post['line'], "the link in a post at {$width} px");
                $this->assertSame('600', $browser->script("return getComputedStyle(document.querySelector('.text p a')).fontWeight;")[0]);
                $browser->screenshot("p557-post-{$width}");
            }
        });
    }

    private function aPost(): void
    {
        $blog = Blog::create(['locale' => 'uk', 'slug' => config('sites.blogs.uk.blog'), 'name' => 'B', 'status' => 'public', 'sort' => 0]);
        $blog->posts()->create([
            'slug' => 'p557-post', 'title' => 'Допис про похід', 'status' => 'published', 'published_at' => '2024-02-18 14:35:29',
            'body' => '<p>Слова навколо <a href="/p557/">посилання в тексті</a> і ще слова.</p>',
        ]);
    }

    /**
     * Every link really drawn on the page, with its line - and NO exception any more. Until P-576 (01.11) the bar's
     * `a[aria-current]` was skipped here: it kept an underline as a «state», which left the aim of P-557 («no line
     * anywhere, in any state») saying one thing while the sheet did another. The bar now marks where the visitor
     * stands with a ground and the weight, so the sweep covers it like every other link.
     */
    private function lined(Browser $browser): array
    {
        return $browser->driver->executeScript(<<<'JS'
            return [...document.querySelectorAll('a')]
                .filter(a => a.getBoundingClientRect().height > 0)
                .filter(a => getComputedStyle(a).textDecorationLine !== 'none')
                .map(a => a.getAttribute('href'));
        JS);
    }

    /** P-557: the five places the owner showed on 29.10, at rest, on hover and on keyboard focus, at 1280 and 375 px. */
    public function test_no_link_of_the_five_places_carries_a_line_at_rest_on_hover_or_on_focus(): void
    {
        $this->tree();
        $this->aPost();

        $this->browse(function (Browser $browser) {
            // [page, the links to hover and focus one by one, a note for the screenshot]
            $places = [
                'blog' => ['/turistichniy-prokat-mandrivnyk/', ['#post-stream h3 a', '.side__all', '.side__blog a']],
                'post' => ['/turistichniy-prokat-mandrivnyk/p557-post/', ['.text a']],
                // The links of the sign-in page are on the sign-in page: this row is about THEM, not about
                // any storefront page (P-626 moved the others off the cart, not this one).
                'forgot' => ['/account/login/', ['main a[href*="forgot-password"]', 'main a[href*="register"]']],
                // P-629: the home page is SOLAR v3 now - its tiles are `a.category`, `a.kit` and the cards of
                // its products, and the rule of P-557 is asked of them exactly as of the old ones.
                'home-tiles' => ['/', ['a.category', '.product a', 'a.kit']],
                'price-table' => ['/category/p473-leaf/', ['main a[href*="/product/"]', 'main a.btn']],
                // P-620 (04.11): the section's children are chips now; the grid of photo buttons is gone.
                'price-sections' => ['/category/p473-top/', ['nav.ct-chips a']],
            ];
            foreach ([[1280, 900], [375, 812]] as [$width, $height]) {
                $this->viewport($browser, $width, $height);
                foreach ($places as $name => [$path, $selectors]) {
                    $browser->visit($this->at8000($path));
                    $this->assertSame([], $this->lined($browser), "{$name} at {$width} px: no link of the page carries a line at rest (P-557)");
                    $found = 0;
                    foreach ($selectors as $selector) {
                        $drawn = $browser->driver->executeScript('return [...document.querySelectorAll(arguments[0])].some(a => a.getBoundingClientRect().height > 0);', [$selector]);
                        if (! $drawn) {
                            continue;
                        }
                        $found++;
                        // the first link of the selector that is really drawn is marked, because Dusk would take the first in the DOM, drawn or not
                        $browser->driver->executeScript('document.querySelectorAll("[data-p557]").forEach(a => a.removeAttribute("data-p557")); [...document.querySelectorAll(arguments[0])].find(a => a.getBoundingClientRect().height > 0).setAttribute("data-p557", "1");', [$selector]);
                        $browser->mouseover('[data-p557]');
                        $this->assertSame('none', $this->read($browser, $selector)['line'], "{$name} {$selector} at {$width} px: no line on hover");
                        $browser->driver->executeScript('[...document.querySelectorAll(arguments[0])].find(a => a.getBoundingClientRect().height > 0).focus();', [$selector]);
                        $focus = $this->read($browser, $selector);
                        $this->assertSame('none', $focus['line'], "{$name} {$selector} at {$width} px: no line on focus");
                    }
                    $this->assertGreaterThan(0, $found, "{$name}: the scan reached at least one of its links");
                    $browser->screenshot("p557-{$name}-{$width}");
                }
            }
        });
    }
}
