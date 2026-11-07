<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Sites\Support\StorefrontMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesAMenuFixture;
use Tests\TestCase;

/**
 * P-451: from any page the whole catalogue and the freshest posts can be reached. A real HTTP request of each
 * page; the links are counted in the markup the buyer gets.
 * P-626: the cart wears the owner's SOLAR theme from this card on, as the home (P-619), the category
 * (P-620) and the product (P-623) already do. What is asked here is the STOREFRONT's frame, so the page
 * read is one that still wears it - `/favourites/`, which needs no fixture. NOT the sign-in page:
 * it is rate-limited (five a minute, P-? `customer-account`), and twenty guards knocking on it turned
 * the whole browser suite red with 429s. The frame is leaving the
 * site page by page; when the last one goes, these claims go with it rather than being pointed somewhere
 * else again.
 */
class StorefrontMenuTest extends TestCase
{
    use CreatesAMenuFixture;
    use RefreshDatabase;

    private function categoryLinks(string $html): array
    {
        preg_match_all('~href="/category/([^/"]+)/"~', $html, $m);

        return array_values(array_unique($m[1]));
    }

    public function test_a_product_page_links_every_published_category_at_every_depth_and_no_hidden_one(): void
    {
        $slugs = $this->menuFixture();
        $this->product('mn-prod');

        // P-623: the product page wears the SOLAR theme, whose header carried one fixed «Каталог» button -
        // the catalogue ROOT named in `sites.landings.categories.catalogue`, which is configuration and not
        // a row of the menu. It is taken out here so the claim stays what it says: the MENU links every
        // published category and no hidden one.
        //
        // P-633 round five took that button out of the header, so with a catalogue present this removes
        // nothing any more. It stays because the root is still named in the FOOTER, and because a shop with
        // no catalogue gets the plain button back - neither is a row of the menu either.
        $catalogue = (string) config('sites.landings.categories.catalogue');
        $links = array_values(array_diff($this->categoryLinks($this->get($this->at('/product/mn-prod/'))->assertOk()->getContent()), [$catalogue]));

        $this->assertEqualsCanonicalizing($slugs, $links);
        $this->assertNotContains('mn-hidden', $links);
        $this->assertNotContains('mn-under-hidden', $links, 'a child of an unpublished section is not reachable');
    }

    public function test_the_same_menu_stands_on_the_home_the_category_the_cart_and_the_blog(): void
    {
        $slugs = $this->menuFixture();

        // P-619: not the home page - it wears the owner's SOLAR theme now, which has a navigation of its own.
        foreach (['/category/mn-tents/', '/favourites/', '/turistichniy-prokat-mandrivnyk/'] as $path) {
            $links = $this->categoryLinks($this->get($this->at($path))->assertOk()->getContent());
            foreach ($slugs as $slug) {
                $this->assertContains($slug, $links, "{$slug} is missing on {$path}");
            }
        }
    }

    public function test_the_bar_holds_four_roots_with_the_repair_fourth_as_on_the_live_site_and_the_rest_behind_the_dots_while_the_side_keeps_the_repair_apart(): void
    {
        $this->menuFixture();
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();

        preg_match('~<nav class="catalogue-bar".*?</nav>~s', $html, $bar);
        $row = preg_replace('~<li class="catalogue-bar__more">.*~s', '', $bar[0]);
        // P-582 hung a submenu of sub-sections under the cells that have them, so the CELLS are counted here - the row's
        // own links - and not every `<li><a` of the bar: the submenu's items are links of the bar too now.
        $cells = preg_replace('~<ul class="catalogue-bar__sub">.*?</ul>~s', '', $row);
        $this->assertSame(4, preg_match_all('~<li[^>]*>\s*<a href~s', $cells));
        // P-558: the repair is the 4th cell (legacy: left_key 111, between the furniture and the ski), not behind the dots where the catalogue order put it
        preg_match_all('~href="/category/([^/"]+)/"~', $cells, $inRow);
        $this->assertSame(['mn-tents', 'mn-bags', 'mn-skis', 'remont-turisticheskogo-snaryazheniya'], $inRow[1]);
        $this->assertMatchesRegularExpression('~catalogue-bar__more.*mn-furniture.*mn-extra~s', $bar[0]);
        $this->assertStringNotContainsString('remont-turisticheskogo-snaryazheniya', substr($bar[0], strpos($bar[0], 'catalogue-bar__more')));
        // the side catalogue is not touched: the repair is still apart at its bottom, after every other root
        $this->assertMatchesRegularExpression('~side__apart.*remont-turisticheskogo-snaryazheniya~s', $html);
        // P-620: a category page wears the SOLAR theme, whose side catalogue is `.ct-catalog`; every other
        // page keeps `.side__catalogue`. The SHAPE is the same in both (P-600: the name beside the details,
        // the sign inside it), which is what this reads.
        if (preg_match('~<nav class="side__catalogue".*?</nav>~s', $html, $side) !== 1) {
            preg_match('~<details class="ct-catalog".*?</nav>~s', $html, $side);
        }
        $this->assertLessThan(strpos($side[0], 'remont-turisticheskogo-snaryazheniya'), strpos($side[0], 'mn-extra'));
    }

    /**
     * P-582: the bar's cells carry their sub-sections, which legacy opens on hover and we showed nowhere - the side
     * catalogue has them, but only under the branch the visitor already stands in.
     *
     * The data is the menu's OWN: StorefrontMenu already reads the whole tree for the side catalogue (one query), so
     * this test holds that the submenu says exactly what that tree says - no second source, nothing invented, and no
     * hidden category smuggled in.
     */
    public function test_each_cell_of_the_bar_carries_its_own_sub_sections_from_the_menus_one_source(): void
    {
        $this->menuFixture();
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        $menu = StorefrontMenu::for('uk');

        preg_match('~<nav class="catalogue-bar".*?</nav>~s', $html, $bar);
        $row = preg_replace('~<li class="catalogue-bar__more">.*~s', '', $bar[0]);

        $expected = [];
        foreach ($menu['bar'] as $item) {
            foreach ($item['children'] as $child) {
                $expected[] = $child['url'];
            }
        }
        $this->assertNotEmpty($expected, 'the fixture has a root with sub-sections, or this test proves nothing');

        preg_match_all('~<ul class="catalogue-bar__sub">(.*?)</ul>~s', $row, $subs);
        $shown = [];
        foreach ($subs[1] as $sub) {
            preg_match_all('~href="([^"]+)"~', $sub, $m);
            $shown = [...$shown, ...$m[1]];
        }
        $this->assertSame($expected, $shown, 'the submenu is the menu tree\'s own children, in its own order');

        // A cell without sub-sections gets no empty layer, and no cell is marked as having one when it has none.
        $withSub = count(array_filter($menu['bar'], fn (array $item): bool => $item['children'] !== []));
        $this->assertSame($withSub, preg_match_all('~catalogue-bar__has-sub~', $row));
        $this->assertSame($withSub, count($subs[1]));
    }

    /** A hidden category is nowhere in the bar either - the submenu reads the same filtered tree (P-582). */
    public function test_the_submenu_shows_no_hidden_category(): void
    {
        $this->menuFixture();
        CatalogueCategory::query()->where('slug', 'mn-tent-2')->update(['is_active' => false]);

        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        preg_match('~<nav class="catalogue-bar".*?</nav>~s', $html, $bar);

        $this->assertStringNotContainsString('mn-tent-2', $bar[0], 'a hidden sub-section is not in the bar');
        $this->assertStringNotContainsString('mn-tent-2-light', $bar[0], 'nor is its child, whose parent is gone');
    }

    public function test_the_blog_block_shows_the_three_newest_published_posts_with_dates_and_all_posts(): void
    {
        $this->menuFixture();
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        preg_match('~<nav class="side__blog".*?</nav>~s', $html, $block);

        $this->assertSame(3, preg_match_all('~<li>~', $block[0]));
        $this->assertLessThan(strpos($block[0], 'third'), strpos($block[0], 'newest'));
        $this->assertStringContainsString('21 квітня 2024', $block[0]);
        $this->assertStringContainsString('datetime="2024-04-21"', $block[0]);
        $this->assertStringNotContainsString('oldest', $block[0]);
        $this->assertStringNotContainsString('draft', $block[0]);
        $this->assertStringContainsString('href="/turistichniy-prokat-mandrivnyk/">Усі записи<', $block[0]);
    }

    public function test_the_titles_are_not_headings_so_the_outline_that_production_has_is_not_changed(): void
    {
        $this->menuFixture();
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();

        preg_match('~<div class="frame">.*~s', $html, $frame);
        preg_match('~<aside.*</aside>~s', $frame[0], $aside);
        $this->assertDoesNotMatchRegularExpression('~<h[1-6]~', $aside[0]);
    }

    public function test_a_page_without_a_blog_still_serves_the_catalogue(): void
    {
        $this->category('only-one');
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();

        $this->assertStringContainsString('href="/category/only-one/"', $html);
        $this->assertStringNotContainsString('side__blog', $html);
    }

    public function test_the_russian_page_has_russian_names_and_russian_addresses(): void
    {
        $this->menuFixture();
        // P-619: a page that still wears the storefront's own header; the home page is the SOLAR theme now.
        $html = $this->get($this->at('/ru/favourites/'))->assertOk()->getContent();

        $this->assertStringContainsString('href="/ru/category/mn-tents/"', $html);
        $this->assertStringContainsString('Категория mn-tents', $html);
    }

    /** The side catalogue of a page: the <details> that are open, as the slugs of the sections that head them, and the links that say they are the page. */
    private function sideState(string $path): array
    {
        $html = $this->get($this->at($path))->assertOk()->getContent();
        // P-620: a category page wears the SOLAR theme, whose side catalogue is `.ct-catalog`; every other
        // page keeps `.side__catalogue`. The SHAPE is the same in both (P-600: the name beside the details,
        // the sign inside it), which is what this reads.
        if (preg_match('~<nav class="side__catalogue".*?</nav>~s', $html, $side) !== 1) {
            preg_match('~<details class="ct-catalog".*?</nav>~s', $html, $side);
        }
        // P-600: the name now stands BEFORE its `<details>`, not inside its `<summary>` - the summary is the sign.
        // P-632 (second review): and it stands inside `.ct-row`, which closes between the two - the pill of
        // the current section has to stop at the line, and an element is what stops it. The pattern is
        // loosened rather than the markup moved back: it reads the ORDER, and the order is what it says.
        preg_match_all('~<a href="/category/([^/"]+)/"[^>]*>[^<]*</a>\s*(?:</span>\s*)?<details open>~', $side[0], $open);
        preg_match_all('~<a href="/category/([^/"]+)/" aria-current="page"~', $side[0], $current);

        return ['open' => $open[1], 'current' => $current[1], 'all' => preg_match_all('~<details>|<details open>~', $side[0])];
    }

    public function test_a_category_page_opens_the_branch_the_visitor_stands_in_and_only_that_one(): void
    {
        $this->menuFixture();
        $other = $this->category('mn-other', uk: 'Інший розділ');
        $this->category('mn-other-child', uk: 'Дитина іншого')->update(['parent_id' => $other->id]);

        // a sub-section with sub-sections of its own: the section above it and it itself are open, the other section is closed
        $state = $this->sideState('/category/mn-tent-2/');
        $this->assertSame(['mn-tents', 'mn-tent-2'], $state['open']);
        $this->assertSame(['mn-tent-2'], $state['current']);
        $this->assertSame(3, $state['all'], 'three branches in the catalogue; two of them open, mn-other stays closed');

        // a leaf: its two ancestors are open, and the leaf is marked
        $state = $this->sideState('/category/mn-tent-2-light/');
        $this->assertSame(['mn-tents', 'mn-tent-2'], $state['open']);
        $this->assertSame(['mn-tent-2-light'], $state['current']);

        // a root with sub-sections: it opens, nothing else does
        $state = $this->sideState('/category/mn-other/');
        $this->assertSame(['mn-other'], $state['open']);
        $this->assertSame(['mn-other'], $state['current']);
        // P-620: the horizontal bar of roots is the storefront's chrome, and a category page wears the
        // owner's SOLAR theme now - its navigation is «Каталог» and three links, not a list of roots, so
        // there is nothing on it to mark. The side catalogue still marks where the visitor stands, which is
        // what the two lines above ask; the bar is asked of a page that still has one.
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        preg_match('~<nav class="catalogue-bar".*?</nav>~s', $html, $bar);
        $this->assertSame(0, preg_match_all('~aria-current="page"~', $bar[0]), 'nothing is current in the bar off a category page');
    }

    public function test_a_page_that_is_not_a_category_opens_nothing_and_marks_nothing(): void
    {
        $this->menuFixture();
        $this->product('mn-prod');

        // P-619: the home page wears the owner's SOLAR theme, which has no side catalogue of its own.
        foreach (['/product/mn-prod/', '/favourites/'] as $path) {
            $state = $this->sideState($path);
            $this->assertSame([], $state['open'], $path);
            $this->assertSame([], $state['current'], $path);
        }
    }

    public function test_the_russian_category_page_opens_its_branch_too(): void
    {
        $this->menuFixture();
        $html = $this->get($this->at('/ru/category/mn-tent-2-light/'))->assertOk()->getContent();

        // P-620: the SOLAR side catalogue marks the current page the same way and opens the same branches;
        // the leaf the visitor stands on carries the theme's own class after the landmark.
        $this->assertMatchesRegularExpression('~<a href="/ru/category/mn-tent-2-light/" aria-current="page"~', $html);
        $this->assertSame(2, preg_match_all('~<details open>~', $html));
    }

    public function test_the_bar_keeps_its_dots_on_a_phone_when_only_roots_are_in_it_and_has_none_for_a_single_root(): void
    {
        // two roots, no apart one: nothing is behind the dots on a wide screen, but on a phone the dots are the way to the second root
        $this->category('one', uk: 'Перший');
        $this->category('two', uk: 'Другий');
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        $this->assertStringContainsString('catalogue-bar__more catalogue-bar__more--phone-only', $html);
    }

    public function test_a_single_root_is_the_whole_bar_and_has_no_dots(): void
    {
        $this->category('only-one');
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();

        $this->assertStringContainsString('catalogue-bar', $html);
        $this->assertStringNotContainsString('catalogue-bar__more', $html);
    }

    /**
     * P-598, third pass: the page is served with NO `hidden` anywhere in the block - neither on the button nor on the
     * lists. Which of them a width shows is the stylesheet's answer, and the sheet answers before the first paint;
     * `hidden` put there by a deferred script answered after it, and the owner saw the open catalogue flash past on
     * every fresh load. This test is the guard on that: an attribute creeping back here brings the flash back.
     */
    public function test_the_catalogue_is_served_with_no_hidden_anywhere_and_names_the_lists_it_folds(): void
    {
        $this->menuFixture();
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();

        // P-620: a category page wears the SOLAR theme, whose side catalogue is `.ct-catalog`; every other
        // page keeps `.side__catalogue`. The SHAPE is the same in both (P-600: the name beside the details,
        // the sign inside it), which is what this reads.
        if (preg_match('~<nav class="side__catalogue".*?</nav>~s', $html, $side) !== 1) {
            preg_match('~<details class="ct-catalog".*?</nav>~s', $html, $side);
        }
        preg_match('~<button type="button" class="side__fold"([^>]*)>([^<]*)</button>~', $side[0], $button);

        $this->assertNotEmpty($button, 'the side catalogue has no phone button');
        $this->assertStringNotContainsString(' hidden', $button[1], 'served `hidden`, the button can only appear after the script runs - which is the flash');
        $this->assertSame(0, preg_match_all('~\shidden(=|\s|>)~', $side[0]), 'nothing in the block carries the `hidden` attribute: hiding is the sheet\'s work now');
        $this->assertStringContainsString('aria-expanded="false"', $button[1], 'folded is the phone\'s first state, and the phone is the only width this button has');
        // The same word as the title, from the same key: the button is the title on a phone, not a second name for it.
        // Taken out of the same markup, because the locale of the storefront is the page's, not this test's.
        preg_match('~<div class="side__title">([^<]*)</div>~', $side[0], $title);
        $this->assertSame('Каталог', trim($title[1]));
        $this->assertSame(trim($title[1]), trim($button[2]));
        // What it folds is named, so the state it announces belongs to something: both lists of the block.
        $this->assertStringContainsString('aria-controls="side-catalogue-sections side-catalogue-apart"', $button[1]);
        $this->assertStringContainsString('<ul id="side-catalogue-sections">', $side[0]);
        $this->assertStringContainsString('<ul class="side__apart" id="side-catalogue-apart">', $side[0]);
    }

    public function test_the_phone_button_names_only_the_list_that_is_there(): void
    {
        $this->category('one', uk: 'Перший');
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();

        $this->assertStringContainsString('aria-controls="side-catalogue-sections"', $html, 'with no section apart there is no second list to name');
        $this->assertStringNotContainsString('side-catalogue-apart', $html);
    }

    /**
     * P-600: a `<summary>` is itself the control that opens its `<details>`, so nothing interactive goes inside one.
     * Chrome's Issues panel said it seven times on one page («Interactive element inside of a <summary> element …
     * will not be reliably accessible to keyboard or screen reader users»), all seven from the side catalogue.
     *
     * Scanned off the disk rather than off one page, for the reason P-433 taught: a count taken from a page ages,
     * a list built from the views cannot. Whoever writes the next `<details>` is held to the same rule.
     */
    public function test_no_summary_in_the_storefront_holds_an_interactive_element(): void
    {
        $seen = 0;
        foreach ((new Finder)->files()->in(resource_path('views/sites/prokat'))->name('*.blade.php') as $file) {
            // The comments of a view are not its markup: a summary quoted in an explanation is not one on a page.
            $source = (string) preg_replace('~\{\{--.*?--\}\}~s', '', $file->getContents());
            preg_match_all('~<summary\b[^>]*>(.*?)</summary>~s', $source, $summaries);
            foreach ($summaries[1] as $inside) {
                $seen++;
                $this->assertSame(0, preg_match('~<(a|button|input|select|textarea|label)\b~i', $inside), $file->getRelativePathname().': a summary holds an interactive element');
            }
        }

        $this->assertGreaterThanOrEqual(5, $seen, 'the scan found the views');
    }

    /** And the two actions the row had are both still there: the name goes to the section, the sign only unfolds. */
    public function test_the_name_of_a_branch_is_a_link_beside_the_sign_that_unfolds_it(): void
    {
        $slugs = $this->menuFixture();
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();

        preg_match('~<li class="side__branch">\s*<a href="([^"]+)"[^>]*>([^<]*)</a>\s*<details[^>]*>\s*<summary class="side__toggle" aria-label="([^"]*)"></summary>~', $html, $row);

        $this->assertNotEmpty($row, 'the branch is not a link beside a summary any more');
        $this->assertStringContainsString($slugs[0], $row[1], 'the name leads to the section it names');
        $this->assertStringContainsString(trim($row[2]), $row[3], 'the sign says which section it unfolds, or a reader hears a bare triangle');
    }
}
