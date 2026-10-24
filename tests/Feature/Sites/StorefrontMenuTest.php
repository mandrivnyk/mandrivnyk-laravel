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

    public function test_the_bar_holds_four_roots_and_the_rest_sits_behind_the_dots_with_the_repair_apart_at_the_bottom_of_the_side(): void
    {
        $this->menuFixture();
        $html = $this->get($this->at('/'))->assertOk()->getContent();

        preg_match('~<nav class="catalogue-bar".*?</nav>~s', $html, $bar);
        $this->assertSame(4, preg_match_all('~<li><a href~', preg_replace('~<li class="catalogue-bar__more">.*~s', '', $bar[0])));
        $this->assertMatchesRegularExpression('~catalogue-bar__more.*mn-extra.*remont-turisticheskogo-snaryazheniya~s', $bar[0]);
        $this->assertMatchesRegularExpression('~side__apart.*remont-turisticheskogo-snaryazheniya~s', $html);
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
}
