<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductRelation;
use App\Modules\Sites\Catalogue\ProductGuide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-339: the guide link and the related products on the product page. Every page test is a real HTTP request.
 */
class ProductGuideAndRelatedTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const RUNNING_UK = '/turistichniy-prokat-mandrivnyk/yak-pidibrati-bigovi-lizhi-ta-palitsi-za-zrostom/';

    private const RUNNING_RU = '/news/kak-podobrat-razmer-begovykh-lyzh-i-palok/';

    private const TENT_UK = '/turistichniy-prokat-mandrivnyk/u-gori-z-ryukzakom-ta-nametom-v-ukran-u-2025-rots-vikliki-ta-mozhlivost-v-umovakh-vonnogo-stanu/';

    private const ACTIVE_UK = '/turistichniy-prokat-mandrivnyk/aktivniy-turizm-v-ukran-pokhodi-v-gori-veloprogulyanki-ta-nsh-mozhlivost/';

    private function inCategory(string $categorySlug, string $productSlug = 'item'): CatalogueProduct
    {
        $category = $this->category($categorySlug);
        $product = $this->product($productSlug);
        $category->products()->attach($product->id, ['sort' => 0]);
        $product->update(['catalogue_category_id' => $category->id]);

        return $product;
    }

    private function page(CatalogueProduct $product, string $locale = 'uk'): string
    {
        return $this->get($this->at(($locale === 'ru' ? '/ru' : '').'/product/'.$product->slug.'/'))->assertOk()->getContent();
    }

    private function relate(CatalogueProduct $from, CatalogueProduct $to, string $kind): void
    {
        CatalogueProductRelation::create(['catalogue_product_id' => $from->id, 'related_product_id' => $to->id, 'kind' => $kind]);
    }

    /** @return array<string, list<string>> */
    private function guideBlock(string $body): array
    {
        preg_match('~<aside class="seo-context-links seo-product-guide".*?</aside>~s', $body, $m);
        $this->assertNotEmpty($m, 'the guide block is on the page');
        preg_match('~<a href="([^"]*)">([^<]*)</a>~', $m[0], $a);

        return ['href' => [$a[1]], 'title' => [html_entity_decode($a[2])], 'hint' => [str_contains($m[0], 'class="hint"') ? 'yes' : 'no']];
    }

    public function test_the_list_names_the_76_categories_in_five_groups(): void
    {
        $groups = array_map('count', ProductGuide::categories());
        $this->assertSame(['running-skis' => 2, 'snowshoes-and-crampons' => 2, 'winter-hike-kit' => 13, 'mountains-with-a-tent' => 22, 'active-tourism' => 37], $groups);
        $all = array_merge(...array_values(ProductGuide::categories()));
        $this->assertCount(76, array_unique($all), 'no category is named twice');
    }

    public function test_the_eight_articles_are_the_ones_the_theme_names(): void
    {
        $urls = [];
        foreach (ProductGuide::articles() as $versions) {
            foreach ($versions as $locale => [$url]) {
                $urls[] = $url;
            }
        }
        sort($urls);
        $this->assertSame([
            '/news/chto-vzyat-v-zimniy-pokhod-v-karpaty-spisok-snaryazheniya/',
            '/news/kak-podobrat-razmer-begovykh-lyzh-i-palok/',
            '/news/snegostupy-i-koshki-dlya-zimnikh-pokhodov-v-karpatakh--arenda-snaryazheniya-v-ukraine/',
            '/turistichniy-prokat-mandrivnyk/aktivniy-turizm-v-ukran-pokhodi-v-gori-veloprogulyanki-ta-nsh-mozhlivost/',
            '/turistichniy-prokat-mandrivnyk/shcho-vzyati-v-zimoviy-pokhid-u-karpati-spisok-sporyadzhennya/',
            '/turistichniy-prokat-mandrivnyk/snigostupi-ta-kishki-prokat-v-karpati-pohid-winter/',
            self::TENT_UK,
            self::RUNNING_UK,
        ], $urls);
    }

    public function test_each_language_leads_to_its_own_article(): void
    {
        $product = $this->inCategory('prokat-begovykh-lyzh-Kiev');

        $uk = $this->guideBlock($this->page($product, 'uk'));
        $this->assertSame([self::RUNNING_UK], $uk['href']);
        $this->assertSame(['Як підібрати бігові лижі та палиці за зростом: таблиця розмірів'], $uk['title']);
        $this->assertSame(['no'], $uk['hint']);

        $ru = $this->guideBlock($this->page($product, 'ru'));
        $this->assertSame([self::RUNNING_RU], $ru['href']);
        $this->assertSame(['Как подобрать беговые лыжи и палки по росту: таблица размеров'], $ru['title']);
        $this->assertSame(['no'], $ru['hint'], 'a two-language article has no note');

        $this->assertStringContainsString('Корисний гайд', $this->page($product, 'uk'));
        $this->assertStringContainsString('Полезный гайд', $this->page($product, 'ru'));
    }

    public function test_an_article_only_in_ukrainian_is_marked_on_the_russian_page_and_only_there(): void
    {
        $product = $this->inCategory('ryukzaki-na-prokat-30l');

        $uk = $this->guideBlock($this->page($product, 'uk'));
        $this->assertSame([self::TENT_UK], $uk['href']);
        $this->assertSame(['no'], $uk['hint']);

        $ru = $this->guideBlock($this->page($product, 'ru'));
        $this->assertSame([self::TENT_UK], $ru['href'], 'the same Ukrainian article');
        $this->assertSame(['yes'], $ru['hint']);
        $this->assertStringContainsString('<p class="hint">Материал на украинском языке</p>', $this->page($product, 'ru'));
    }

    /**
     * The facts of production the list must keep: an own slug and a parent's slug decide alike, an earlier step
     * wins over a later one, and a category nothing named gets the default - there is no "no guide".
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pinnedCategories(): array
    {
        return [
            'zim before palat' => ['prokat-zimnikh-palatok-Kiev', 'winter-hike-kit'],
            'zim before spalnik' => ['arenda-zimnego-spalnika-Kiev', 'winter-hike-kit'],
            'lyzh only through the parent' => ['prokat-chekhlov-Kiev', 'winter-hike-kit'],
            'snow only through the parent' => ['prokat-snoubordov-Kiev', 'winter-hike-kit'],
            'sneg under an else-root' => ['prokat-snegostupov-kiev', 'snowshoes-and-crampons'],
            'koshek' => ['prokat-koshek-Kiev', 'snowshoes-and-crampons'],
            'lyzhnykh-botinok before lyzh' => ['prokat-lyzhnykh-botinok-Kiev', 'running-skis'],
            'lyzhnykh-palok is only lyzh' => ['prokat-lyzhnykh-palok-Kiev', 'winter-hike-kit'],
            'ryukzak through the parent' => ['prokat-germomeshkov-Kiev', 'mountains-with-a-tent'],
            'palat through the parent' => ['tenty-shatry', 'mountains-with-a-tent'],
            'else' => ['prokat-gorelok', 'active-tourism'],
            'the retired root, else' => ['prokat-snaryazheniya', 'active-tourism'],
        ];
    }

    #[DataProvider('pinnedCategories')]
    public function test_pinned_pairs_of_production(string $slug, string $article): void
    {
        $this->assertContains($slug, ProductGuide::categories()[$article]);
    }

    public function test_a_category_that_is_not_in_the_list_and_a_product_without_one_get_the_default_article(): void
    {
        $this->assertSame(self::ACTIVE_UK, ProductGuide::for('a-new-category', 'uk')['url']);
        $this->assertSame(self::ACTIVE_UK, ProductGuide::for(null, 'ru')['url']);
        $this->assertTrue(ProductGuide::for(null, 'ru')['ukrainianOnly']);

        $product = $this->product('no-category');
        $this->assertSame([self::ACTIVE_UK], $this->guideBlock($this->page($product))['href']);
    }

    public function test_related_products_are_two_lists_by_kind_and_follow_the_direction(): void
    {
        $main = $this->product('main');
        $cross = $this->product('with-it');
        $up = $this->product('see-also');
        $this->relate($main, $cross, 'cross');
        $this->relate($main, $up, 'up');

        $body = $this->page($main);
        $crossBlock = $this->section($body, 'cross');
        $upBlock = $this->section($body, 'up');
        $this->assertStringContainsString('/product/with-it/', $crossBlock);
        $this->assertStringNotContainsString('/product/see-also/', $crossBlock);
        $this->assertStringContainsString('/product/see-also/', $upBlock);
        $this->assertStringNotContainsString('/product/with-it/', $upBlock);
        $this->assertStringContainsString('Із цим товаром також беруть напрокат', $crossBlock);
        $this->assertStringContainsString('Рекомендуємо подивитись', $upBlock);
        $this->assertStringContainsString('С этим товаром также берут напрокат', $this->page($main, 'ru'));

        // The link is one-way: the related product does not list the one that points to it.
        $reverse = $this->page($cross);
        $this->assertStringNotContainsString('related-cross', $reverse);
        $this->assertStringNotContainsString('related-up', $reverse);
        $this->assertStringNotContainsString('/product/main/', $reverse);
    }

    public function test_an_unpublished_target_is_not_shown_and_an_empty_list_is_not_printed(): void
    {
        $main = $this->product('main');
        $hidden = $this->product('hidden', false);
        $this->relate($main, $hidden, 'cross');

        $body = $this->page($main);
        $this->assertStringNotContainsString('/product/hidden/', $body);
        $this->assertStringNotContainsString('related-cross', $body);
        $this->assertStringNotContainsString('also_bought', $body);
    }

    public function test_the_cross_list_drops_the_product_itself_the_up_list_does_not(): void
    {
        $main = $this->product('main');
        $this->relate($main, $main, 'cross');
        $this->relate($main, $main, 'up');

        $body = $this->page($main);
        $this->assertStringNotContainsString('related-cross', $body);
        $this->assertStringContainsString('related-up', $body);
    }

    public function test_the_newest_come_first_and_twelve_at_most(): void
    {
        $main = $this->product('main');
        for ($i = 1; $i <= 14; $i++) {
            $p = $this->product("rel-{$i}");
            $p->update(['legacy_id' => 100 + $i]);
            $this->relate($main, $p, 'cross');
        }

        $block = $this->section($this->page($main), 'cross');
        preg_match_all('~/product/(rel-\d+)/~', $block, $m);
        $this->assertSame(array_map(fn ($i) => "rel-{$i}", range(14, 3)), $m[1], 'twelve, the highest legacy id first');
    }

    private function section(string $body, string $kind): string
    {
        $this->assertSame(1, preg_match('~<section class="related related-'.$kind.'">.*?</section>~s', $body, $m), "the {$kind} list is on the page");

        return $m[0];
    }
}
