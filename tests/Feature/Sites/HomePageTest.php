<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Concerns\ReadsJsonLd;
use Tests\TestCase;

/**
 * P-326: the home page in two languages. The numbers expected are the fixture's own, counted here; the
 * texts are the rows' (a category's name, a set's members) and the theme's (the card, the headings, the FAQ).
 * The types of the structured data are compared with the production snapshot's, read from the file.
 */
class HomePageTest extends TestCase
{
    use CreatesStorefrontRecords;
    use ReadsJsonLd;
    use RefreshDatabase;

    private const SNAPSHOT = 'docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json';

    private CatalogueProduct $first;

    private CatalogueProduct $second;

    protected function setUp(): void
    {
        parent::setUp();

        // Roots: two served, one inactive. Popular: one served child, one whose parent is inactive, one inactive.
        $root = $this->category('hp-root', true, 'Корінь Один', 'Корень Один');
        $this->category('hp-root-two', true, 'Корінь Два', 'Корень Два');
        $this->category('hp-root-off', false);
        $this->category('hp-popular', true, 'Популярна', 'Популярная')->update(['parent_id' => $root->id, 'show_on_homepage' => true]);
        $this->category('hp-plain', true)->update(['parent_id' => $root->id]);
        $this->category('hp-popular-off', false)->update(['parent_id' => $root->id, 'show_on_homepage' => true]);
        $this->category('hp-orphan', true)->update(['parent_id' => $this->category('hp-root-closed', false)->id, 'show_on_homepage' => true]);

        $this->first = $this->product('hp-first', true, 'Перший товар', 'Первый товар');
        $this->second = $this->product('hp-second', true, 'Другий товар', 'Второй товар');
        $hidden = $this->product('hp-hidden', false);

        $promo = CatalogueCollection::create(['legacy_id' => 'promo', 'slug' => 'promo', 'sort' => 2]);
        $promo->translations()->create(['locale' => 'ru', 'name' => 'Промо']);
        foreach ([$this->second, $hidden, $this->first] as $sort => $product) {
            $promo->entries()->create(['catalogue_product_id' => $product->id, 'sort' => $sort, 'legacy_id' => "promo:{$product->id}"]);
        }
        // The other set exists but is not on the home page (legacy's settings name `bestsellers` and `promo` only).
        $other = CatalogueCollection::create(['legacy_id' => '123', 'slug' => '123', 'sort' => 0]);
        $other->entries()->create(['catalogue_product_id' => $this->product('hp-other')->id, 'sort' => 0, 'legacy_id' => '123:x']);
    }

    private function block(string $html, string $class): string
    {
        $this->assertSame(1, preg_match('~<ul class="'.preg_quote($class, '~').'">(.*?)</ul>~s', $html, $m), "{$class} is on the page");

        return $m[1];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function languages(): array
    {
        return ['uk' => ['/', 'uk'], 'ru' => ['/ru/', 'ru']];
    }

    #[DataProvider('languages')]
    public function test_the_home_page_answers_200_and_carries_its_three_blocks(string $path, string $locale): void
    {
        $html = $this->get($this->at($path))->assertOk()->getContent();

        $this->assertSame(3, substr_count($this->between($html, 'home-intents', '</section>'), '<li>'), 'three scenario cards');
        $roots = $this->block($html, 'home-categories home-categories--roots');
        $this->assertSame(2, substr_count($roots, '<li>'), 'the served roots only');
        $popular = $this->block($html, 'home-categories home-categories--popular');
        $this->assertSame(1, substr_count($popular, '<li>'), 'a popular category counts when it and its parents are published');
        $this->assertSame(1, substr_count($html, 'data-collection='), 'the set that is in the settings and in the data; `bestsellers` has no row, `123` is not on the page');
        $this->assertSame(1, substr_count($html, 'data-collection="promo"'));
    }

    #[DataProvider('languages')]
    public function test_the_names_are_the_rows_and_the_set_keeps_its_order_and_hides_what_is_unpublished(string $path, string $locale): void
    {
        $html = $this->get($this->at($path))->assertOk()->getContent();

        $this->assertStringContainsString($locale === 'uk' ? 'Корінь Один' : 'Корень Один', $html);
        $this->assertStringContainsString('/'.($locale === 'uk' ? '' : 'ru/').'category/hp-root/', $html);
        $this->assertStringContainsString($locale === 'uk' ? 'Популярна' : 'Популярная', $this->block($html, 'home-categories home-categories--popular'));

        $set = $this->between($html, 'data-collection="promo"', '</section>');
        $this->assertSame(2, substr_count($set, '<li>'), 'the unpublished product is not listed');
        $this->assertStringNotContainsString('hp-hidden', $set);
        $this->assertLessThan(strpos($set, 'hp-first'), strpos($set, 'hp-second'), 'the set keeps its own order');
        $this->assertStringContainsString('hp-first', $set);
        $this->assertStringNotContainsString('hp-other', $html);
        $this->assertStringContainsString($locale === 'uk' ? 'Найкращі пропозиції пункту прокату' : 'Лучшие предложения пункта проката', $html);
    }

    public function test_the_cards_lead_to_the_three_landings_in_the_language_of_the_page(): void
    {
        foreach ([['/', 'uk'], ['/ru/', 'ru']] as [$path, $locale]) {
            $cards = $this->between($this->get($this->at($path))->getContent(), 'home-intents', '</section>');
            foreach ((array) config('sites.landings.pages') as $page) {
                $this->assertStringContainsString('href="'.StorefrontUrl::path($locale, $page['slug'][$locale]).'"', $cards);
            }
        }
    }

    public function test_the_structured_data_has_the_types_of_the_snapshot_on_each_home_page(): void
    {
        $snapshot = json_decode((string) file_get_contents(base_path(self::SNAPSHOT)), true, 512, JSON_THROW_ON_ERROR)['pages'];
        $expected = [];
        foreach ($snapshot as $page) {
            if (in_array($page['url'], ['https://prokat.mandrivnyk.kiev.ua/', 'https://prokat.mandrivnyk.kiev.ua/ru/'], true)) {
                $expected[parse_url($page['url'], PHP_URL_PATH)] = $page['json_ld_types'];
            }
        }
        $this->assertCount(2, $expected);

        foreach ($expected as $path => $types) {
            $found = $this->jsonLdTypes($this->jsonLdBlocks($this->get($this->at($path))->getContent()));
            $this->assertSame($types, $found, "{$path}: the types of the snapshot");
        }
        $this->assertCount(12, $expected['/']);
        $this->assertCount(8, $expected['/ru/']);
    }

    public function test_the_faq_is_the_themes_own_six_questions_in_ukrainian_only(): void
    {
        $uk = $this->get($this->at('/'))->getContent();
        $faq = $this->jsonLdObjects($this->jsonLdBlocks($uk), 'FAQPage');
        $this->assertCount(1, $faq);
        $this->assertCount(6, $faq[0]['mainEntity']);
        // P-451: the questions are the page's own block (<main>); the menu beside it opens its sections with the same element.
        preg_match('~<main>.*?</main>~s', $uk, $main);
        $this->assertSame(6, substr_count($main[0], '<details'));
        foreach ($faq[0]['mainEntity'] as $question) {
            $this->assertStringContainsString($question['name'], $uk, 'the structured question is a visible one');
        }
        $this->assertStringContainsString('href="/faq/"', $uk);

        $ru = $this->get($this->at('/ru/'))->getContent();
        $this->assertSame([], $this->jsonLdObjects($this->jsonLdBlocks($ru), 'FAQPage'));
        preg_match('~<main>.*?</main>~s', $ru, $ruMain);
        $this->assertStringNotContainsString('<details', $ruMain[0]);
    }

    public function test_website_is_on_the_ukrainian_home_page_alone(): void
    {
        $this->assertCount(1, $this->jsonLdObjects($this->jsonLdBlocks($this->get($this->at('/'))->getContent()), 'WebSite'));
        foreach (['/ru/', '/category/hp-root/', '/ru/category/hp-root/', '/product/hp-first/', '/prokat-na-vykhidni/'] as $path) {
            $this->assertSame([], $this->jsonLdObjects($this->jsonLdBlocks($this->get($this->at($path))->getContent()), 'WebSite'), "{$path} has no WebSite");
        }
    }

    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $this->assertNotFalse($start, "{$from} is on the page");

        return substr($html, $start, strpos($html, $to, $start) - $start);
    }
}
