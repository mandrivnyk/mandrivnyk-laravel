<?php

namespace Tests\Feature\Sites;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesAMenuFixture;
use Tests\TestCase;

/**
 * P-451: from any page the whole catalogue and the freshest posts can be reached. A real HTTP request of each
 * page; the links are counted in the markup the buyer gets.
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

        $links = $this->categoryLinks($this->get($this->at('/product/mn-prod/'))->assertOk()->getContent());

        $this->assertEqualsCanonicalizing($slugs, $links);
        $this->assertNotContains('mn-hidden', $links);
        $this->assertNotContains('mn-under-hidden', $links, 'a child of an unpublished section is not reachable');
    }

    public function test_the_same_menu_stands_on_the_home_the_category_the_cart_and_the_blog(): void
    {
        $slugs = $this->menuFixture();

        foreach (['/', '/category/mn-tents/', '/cart/', '/turistichniy-prokat-mandrivnyk/'] as $path) {
            $links = $this->categoryLinks($this->get($this->at($path))->assertOk()->getContent());
            foreach ($slugs as $slug) {
                $this->assertContains($slug, $links, "{$slug} is missing on {$path}");
            }
        }
    }

    public function test_the_bar_holds_four_roots_with_the_repair_fourth_as_on_the_live_site_and_the_rest_behind_the_dots_while_the_side_keeps_the_repair_apart(): void
    {
        $this->menuFixture();
        $html = $this->get($this->at('/'))->assertOk()->getContent();

        preg_match('~<nav class="catalogue-bar".*?</nav>~s', $html, $bar);
        $row = preg_replace('~<li class="catalogue-bar__more">.*~s', '', $bar[0]);
        $this->assertSame(4, preg_match_all('~<li><a href~', $row));
        // P-558: the repair is the 4th cell (legacy: left_key 111, between the furniture and the ski), not behind the dots where the catalogue order put it
        preg_match_all('~href="/category/([^/"]+)/"~', $row, $inRow);
        $this->assertSame(['mn-tents', 'mn-bags', 'mn-skis', 'remont-turisticheskogo-snaryazheniya'], $inRow[1]);
        $this->assertMatchesRegularExpression('~catalogue-bar__more.*mn-furniture.*mn-extra~s', $bar[0]);
        $this->assertStringNotContainsString('remont-turisticheskogo-snaryazheniya', substr($bar[0], strpos($bar[0], 'catalogue-bar__more')));
        // the side catalogue is not touched: the repair is still apart at its bottom, after every other root
        $this->assertMatchesRegularExpression('~side__apart.*remont-turisticheskogo-snaryazheniya~s', $html);
        preg_match('~<nav class="side__catalogue".*?</nav>~s', $html, $side);
        $this->assertLessThan(strpos($side[0], 'remont-turisticheskogo-snaryazheniya'), strpos($side[0], 'mn-extra'));
    }

    public function test_the_blog_block_shows_the_three_newest_published_posts_with_dates_and_all_posts(): void
    {
        $this->menuFixture();
        $html = $this->get($this->at('/'))->assertOk()->getContent();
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
        $html = $this->get($this->at('/'))->assertOk()->getContent();

        preg_match('~<div class="frame">.*~s', $html, $frame);
        preg_match('~<aside.*</aside>~s', $frame[0], $aside);
        $this->assertDoesNotMatchRegularExpression('~<h[1-6]~', $aside[0]);
    }

    public function test_a_page_without_a_blog_still_serves_the_catalogue(): void
    {
        $this->category('only-one');
        $html = $this->get($this->at('/'))->assertOk()->getContent();

        $this->assertStringContainsString('href="/category/only-one/"', $html);
        $this->assertStringNotContainsString('side__blog', $html);
    }

    public function test_the_russian_page_has_russian_names_and_russian_addresses(): void
    {
        $this->menuFixture();
        $html = $this->get($this->at('/ru/'))->assertOk()->getContent();

        $this->assertStringContainsString('href="/ru/category/mn-tents/"', $html);
        $this->assertStringContainsString('Категория mn-tents', $html);
    }

    /** The side catalogue of a page: the <details> that are open, as the slugs of the sections that head them, and the links that say they are the page. */
    private function sideState(string $path): array
    {
        $html = $this->get($this->at($path))->assertOk()->getContent();
        preg_match('~<nav class="side__catalogue".*?</nav>~s', $html, $side);
        preg_match_all('~<details open>\s*<summary><a href="/category/([^/"]+)/"~', $side[0], $open);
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
        // and a root that stands in the bar says so there too (the bar and the side are two lists of the same pages)
        $html = $this->get($this->at('/category/mn-tents/'))->assertOk()->getContent();
        preg_match('~<nav class="catalogue-bar".*?</nav>~s', $html, $bar);
        $this->assertSame(1, preg_match_all('~aria-current="page"~', $bar[0]));
    }

    public function test_a_page_that_is_not_a_category_opens_nothing_and_marks_nothing(): void
    {
        $this->menuFixture();
        $this->product('mn-prod');

        foreach (['/', '/product/mn-prod/', '/cart/'] as $path) {
            $state = $this->sideState($path);
            $this->assertSame([], $state['open'], $path);
            $this->assertSame([], $state['current'], $path);
        }
    }

    public function test_the_russian_category_page_opens_its_branch_too(): void
    {
        $this->menuFixture();
        $html = $this->get($this->at('/ru/category/mn-tent-2-light/'))->assertOk()->getContent();

        $this->assertStringContainsString('<a href="/ru/category/mn-tent-2-light/" aria-current="page">', $html);
        $this->assertSame(2, preg_match_all('~<details open>~', $html));
    }

    public function test_the_bar_keeps_its_dots_on_a_phone_when_only_roots_are_in_it_and_has_none_for_a_single_root(): void
    {
        // two roots, no apart one: nothing is behind the dots on a wide screen, but on a phone the dots are the way to the second root
        $this->category('one', uk: 'Перший');
        $this->category('two', uk: 'Другий');
        $html = $this->get($this->at('/'))->assertOk()->getContent();
        $this->assertStringContainsString('catalogue-bar__more catalogue-bar__more--phone-only', $html);
    }

    public function test_a_single_root_is_the_whole_bar_and_has_no_dots(): void
    {
        $this->category('only-one');
        $html = $this->get($this->at('/'))->assertOk()->getContent();

        $this->assertStringContainsString('catalogue-bar', $html);
        $this->assertStringNotContainsString('catalogue-bar__more', $html);
    }
}
