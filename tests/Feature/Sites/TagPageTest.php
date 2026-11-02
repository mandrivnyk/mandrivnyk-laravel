<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Seo\NoindexRule;
use App\Modules\Sites\Seo\PageMeta;
use App\Modules\Sites\Seo\Sitemap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-344: the tag page. Every test is a real HTTP request. Oracle: the legacy tree (ADR 0034) -
 * `routing.php` 21/74/131, `shopFrontendTag.action.php`, the theme's `head.html` 6-8; the snapshot has no tag page.
 */
class TagPageTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function tag(?string $uk, ?string $ru, array $products = []): CatalogueTag
    {
        $tag = CatalogueTag::create([]);
        foreach (['uk' => $uk, 'ru' => $ru] as $locale => $name) {
            if ($name !== null) {
                $tag->translations()->create(['locale' => $locale, 'name' => $name]);
            }
        }
        $tag->products()->attach(array_map(fn (CatalogueProduct $p) => $p->id, $products));

        return $tag;
    }

    private function priced(CatalogueProduct $product): CatalogueProduct
    {
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        $tariff->tiers()->create(['day' => 2, 'price' => 120]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3800, 'is_available' => true, 'sort' => 0]);

        return $product;
    }

    /** @return list<string> */
    private function listed(string $html): array
    {
        preg_match('~<ul class="products">(.*?)</ul>~s', $html, $block);
        preg_match_all('~href="(?:/ru)?/product/([^"/]+)/"~', $block[1] ?? '', $m);

        return $m[1];
    }

    public function test_it_lists_the_published_products_of_the_tag_by_id_with_the_card_of_the_category(): void
    {
        $b = $this->priced($this->product('bbb', uk: 'Бета'));
        $a = $this->priced($this->product('aaa', uk: 'Альфа'));
        $hidden = $this->product('hidden', published: false);
        $this->product('stranger');
        $this->tag('намети', 'палатки', [$a, $b, $hidden]);

        $response = $this->get($this->at('/tag/'.rawurlencode('намети').'/'))->assertOk();
        $html = $response->getContent();

        $this->assertSame(['bbb', 'aaa'], $this->listed($html), 'by product id; the unpublished and the stranger are not there');
        $this->assertStringContainsString('<h1>намети</h1>', $html);
        $this->assertStringContainsString('120 грн', $html, 'the card has the rate of the category card');
        $this->assertStringContainsString('3 800 грн', $html, 'and the deposit');
        $this->assertStringContainsString('<title>намети — оренда у Києві | Mandrivnyk</title>', $html);
        $this->assertStringContainsString('<meta name="description" content="намети в оренду у Києві. Актуальні ціни, доставка по Україні та онлайн-бронювання.">', $html);

        $ru = $this->get($this->at('/ru/tag/'.rawurlencode('палатки').'/'))->assertOk()->getContent();
        $this->assertSame(['bbb', 'aaa'], $this->listed($ru));
        $this->assertStringContainsString('<title>палатки — аренда в Киеве | Mandrivnyk</title>', $ru);
        $this->assertStringContainsString('палатки в аренду в Киеве. Актуальные цены, доставка по Украине и онлайн-бронирование.', $ru);
    }

    /** P-470: the category page is a list of ROWS now; the tag keeps the tile it shares with the search (and the home page). */
    public function test_the_card_is_the_same_markup_as_the_search_page_prints(): void
    {
        $product = $this->priced($this->product('card'));
        $this->tag('мітка', 'метка', [$product]);
        $category = $this->category('cat');
        $category->products()->attach($product->id, ['sort' => 0]);

        $card = fn (string $html) => trim(preg_replace('/\s+/', ' ', preg_match('~<ul class="products">(.*?)</ul>~s', $html, $m) ? $m[1] : ''));
        $fromTag = $card($this->get($this->at('/tag/'.rawurlencode('мітка').'/'))->getContent());
        $fromSearch = $card($this->get($this->at('/search/?query=card'))->getContent());

        $this->assertNotSame('', $fromTag);
        $this->assertSame($fromSearch, $fromTag);
        $this->assertStringNotContainsString('class="btn"', $fromTag, 'the row of a category (P-470) is not the tile');
    }

    public function test_noindex_follow_stands_on_the_page_in_both_languages_and_nofollow_does_not(): void
    {
        $this->tag('мітка', 'метка', [$this->product('one')]);

        foreach (['/tag/'.rawurlencode('мітка').'/', '/ru/tag/'.rawurlencode('метка').'/', '/tag/'.rawurlencode('мітка').'/?page=2'] as $path) {
            $html = $this->get($this->at($path))->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, '<meta name="robots" content="noindex,follow">'), $path);
            // The claim is about the DIRECTIVE, not about the word: P-589 put four `rel="nofollow"` links in the
            // frame (the bar of guest lists), and they say nothing about this page. So the robots tag is read on
            // its own, which is what the test always meant.
            preg_match_all('~<meta name="robots" content="([^"]*)">~', $html, $robots);
            $this->assertSame(['noindex,follow'], $robots[1], $path);
        }
    }

    public function test_the_rule_is_the_themes_for_a_tag_and_a_brand_and_nothing_else(): void
    {
        $this->assertSame('noindex,follow', NoindexRule::for('/ru/tag/x/'));
        $this->assertSame('noindex,follow', NoindexRule::for('/brand/x/'));
        $this->assertFalse(NoindexRule::for('/category/tags/'));
        $this->assertFalse(NoindexRule::for('/product/x/'));
    }

    public function test_a_tag_page_is_not_in_the_sitemap_and_the_ordinary_pages_are_not_noindex(): void
    {
        $product = $this->product('one');
        $this->tag('мітка', 'метка', [$product]);

        foreach (Sitemap::entries() as $entry) {
            $this->assertStringNotContainsString('/tag/', $entry['path']);
        }
        $this->assertStringNotContainsString('/tag/', $this->get($this->at('/sitemap.xml'))->assertOk()->getContent());
        $this->assertStringNotContainsString('noindex', $this->get($this->at('/product/one/'))->getContent());
    }

    public function test_an_unknown_tag_is_404_but_a_tag_with_nothing_to_list_is_an_empty_200_in_both_languages_and_so_is_a_page_past_the_end(): void
    {
        $this->tag('порожня', 'пустая', [$this->product('hidden', published: false)]);
        $this->tag('без товарів', 'без товаров');
        $this->tag('одна', 'одна', [$this->product('one')]);

        $this->get($this->at('/tag/'.rawurlencode('немає').'/'))->assertNotFound();
        // P-356, owner's decision (departure from legacy's 404): every tag of the list answers 200.
        foreach ([
            '/tag/'.rawurlencode('порожня').'/',
            '/ru/tag/'.rawurlencode('пустая').'/',
            '/tag/'.rawurlencode('без товарів').'/',
            '/ru/tag/'.rawurlencode('без товаров').'/',
        ] as $path) {
            $html = $this->get($this->at($path))->assertOk()->getContent();
            $this->assertSame([], $this->listed($html), $path.': no cards');
            $this->assertStringNotContainsString('class="products"', $html, $path);
            $this->assertMatchesRegularExpression('~Товар(ів не знайдено|ов не найдено)\.~u', $html, $path.': the line is visible');
            $this->assertStringContainsString('content="noindex,follow"', $html, $path);
        }
        $html = $this->get($this->at('/tag/'.rawurlencode('одна').'/?page=5'))->assertOk()->getContent();
        $this->assertSame([], $this->listed($html));
        $this->assertStringContainsString('Товарів не знайдено.', $html);
    }

    public function test_the_address_is_the_name_in_the_pages_language_and_a_case_variant_goes_to_the_stored_spelling(): void
    {
        $this->tag('Намети Terra', 'Палатки Terra', [$this->product('one')]);

        $this->get($this->at('/tag/'.rawurlencode('Палатки Terra').'/'))->assertNotFound();
        $this->get($this->at('/tag/'.rawurlencode('намети terra').'/?x=1'))
            ->assertStatus(301)->assertRedirect($this->at('/tag/'.rawurlencode('Намети Terra').'/?x=1'));
        $this->assertSame(['one'], $this->listed($this->get($this->at('/tag/'.rawurlencode('Намети Terra').'/'))->assertOk()->getContent()));
    }

    public function test_it_pages_by_thirty_and_prints_the_page_in_the_title(): void
    {
        $products = [];
        for ($i = 1; $i <= 31; $i++) {
            $products[] = $this->product('p'.$i);
        }
        $this->tag('багато', 'много', $products);
        $path = '/tag/'.rawurlencode('багато').'/';

        $this->assertCount(30, $this->listed($this->get($this->at($path))->getContent()));
        $second = $this->get($this->at($path.'?page=2'))->assertOk()->getContent();
        $this->assertSame(['p31'], $this->listed($second));
        $this->assertStringContainsString('<title>багато — оренда у Києві | Mandrivnyk — сторінка 2</title>', $second);
        // Page two names page one as its canonical: the `?page=N` suffix of the theme is the CATEGORY's
        // (`site/themes/supreme/index.head.html` line 103), while the title's suffix is the tag action's own.
        $this->assertStringContainsString('<link rel="canonical" href="'.$this->at($path).'">', $second);
        preg_match_all('~<link rel="(?:canonical|alternate)"[^>]*>~', $second, $links);
        $this->assertNotSame([], $links[0]);
        foreach ($links[0] as $link) {
            $this->assertStringNotContainsString('page=', $link);
        }
        $this->assertSame(
            ['title' => 'x — аренда в Киеве | Mandrivnyk — страница 3', 'description' => 'x в аренду в Киеве. Актуальные цены, доставка по Украине и онлайн-бронирование. — страница 3'],
            PageMeta::tag('ru', 'x', 3),
        );
        // No redirect past the last page (legacy's belongs to `frontend_category`): an empty list.
        $this->assertSame([], $this->listed($this->get($this->at($path.'?page=9'))->assertOk()->getContent()));
    }

    public function test_a_tag_without_a_ukrainian_name_has_the_russian_name_as_its_ukrainian_address(): void
    {
        $product = $this->product('bag');
        $this->tag(null, 'рюкзак bison 100', [$product]);
        $this->tag('намети', 'палатки', [$product]);
        $this->tag('лижі', 'лыжи', [$this->product('skis')]);

        $address = rawurlencode('рюкзак bison 100');
        $uk = $this->get($this->at('/tag/'.$address.'/'))->assertOk()->getContent();
        $ru = $this->get($this->at('/ru/tag/'.$address.'/'))->assertOk()->getContent();
        $this->assertSame(['bag'], $this->listed($uk));
        $this->assertSame($this->listed($ru), $this->listed($uk), 'the same products as the Russian page');
        $this->assertStringContainsString('<h1>рюкзак bison 100</h1>', $uk);
        $this->assertStringContainsString('content="noindex,follow"', $uk);
        $this->assertStringContainsString('hreflang="uk"', $uk, 'both languages have an address now');
        $this->assertStringContainsString('hreflang="ru"', $uk);

        // A rule, not an exception for one tag: the Russian name of a tag that HAS a Ukrainian one is no Ukrainian address.
        $this->get($this->at('/tag/'.rawurlencode('лыжи').'/'))->assertNotFound();
        // A letter-case variant still goes to the stored spelling.
        $this->get($this->at('/tag/'.rawurlencode('Рюкзак Bison 100').'/'))->assertStatus(301)->assertRedirect($this->at('/tag/'.$address.'/'));

        // The product page prints the Russian name there, and now links it to the address that carries the same name.
        $page = $this->get($this->at('/product/bag/'))->assertOk()->getContent();
        $this->assertStringContainsString('<a href="/tag/'.$address.'/">рюкзак bison 100</a>', $page);
        $this->assertStringContainsString('<a href="/tag/%D0%BD%D0%B0%D0%BC%D0%B5%D1%82%D0%B8/">намети</a>', $page);
    }

    public function test_the_tags_on_the_product_page_are_links_to_their_own_page_in_the_pages_language(): void
    {
        $product = $this->product('tent');
        $this->tag('намети', 'палатки', [$product]);

        $uk = $this->get($this->at('/product/tent/'))->assertOk()->getContent();
        $ru = $this->get($this->at('/ru/product/tent/'))->assertOk()->getContent();
        $this->assertStringContainsString('<a href="/tag/%D0%BD%D0%B0%D0%BC%D0%B5%D1%82%D0%B8/">намети</a>', $uk);
        $this->assertStringContainsString('<a href="/ru/tag/%D0%BF%D0%B0%D0%BB%D0%B0%D1%82%D0%BA%D0%B8/">палатки</a>', $ru);
    }

    public function test_the_tag_page_sets_no_cookie(): void
    {
        $this->tag('мітка', 'метка', [$this->product('one')]);

        $response = $this->get($this->at('/tag/'.rawurlencode('мітка').'/'))->assertOk();
        $this->assertSame([], $response->headers->getCookies());
    }
}
