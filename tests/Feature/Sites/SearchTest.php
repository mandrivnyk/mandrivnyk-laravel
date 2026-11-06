<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Sites\Catalogue\ProductSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-453: the search of the storefront. Every test is a real HTTP request. Production's page (measured 2026-10-24 on
 * `/search/?query=...`) is the oracle for the frame: the heading, the title, the line for nothing found, `noindex,follow`,
 * the canonical with no query; what is searched is our decision, written in {@see ProductSearch}.
 * P-626: the cart wears the owner's SOLAR theme from this card on, as the home (P-619), the category
 * (P-620) and the product (P-623) already do. What is asked here is the STOREFRONT's frame, so the page
 * read is one that still wears it - `/favourites/`, which needs no fixture. NOT the sign-in page:
 * it is rate-limited (five a minute, P-? `customer-account`), and twenty guards knocking on it turned
 * the whole browser suite red with 429s. The frame is leaving the
 * site page by page; when the last one goes, these claims go with it rather than being pointed somewhere
 * else again.
 */
class SearchTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function named(string $slug, string $uk, ?string $item = null, ?string $ru = null, ?string $itemRu = null, bool $published = true): CatalogueProduct
    {
        $product = $this->product($slug, $published, $uk, $ru ?? 'Товар '.$slug);
        $product->translations()->where('locale', 'uk')->update(['item_name' => $item]);
        $product->translations()->where('locale', 'ru')->update(['item_name' => $itemRu]);

        return $product;
    }

    /** @return list<string> */
    private function found(string $query, string $prefix = ''): array
    {
        $response = $this->get($this->at($prefix.'/search/?'.http_build_query(['query' => $query])))->assertOk();
        preg_match('~<ul class="products">(.*?)</ul>~s', $response->getContent(), $block);
        preg_match_all('~href="(?:/ru)?/product/([^"/]+)/"~', $block[1] ?? '', $m);

        return $m[1];
    }

    public function test_it_finds_by_the_rental_name_and_by_the_name_of_the_thing(): void
    {
        $this->named('tent-a', 'Прокат тримісного намету Alfa', 'Намет Alfa 3');
        $this->named('tent-b', 'Оренда двомісної палатки Beta', 'Намет Beta 2');
        $this->named('stove', 'Прокат пальника Gamma', 'Пальник Gamma');

        $this->assertSame(['tent-a', 'tent-b'], $this->found('намет'), 'the word "намет" is in the name of one and in the item name of both');
        $this->assertSame(['tent-a'], $this->found('тримісного'), 'a word only in the rental name');
        $this->assertSame(['tent-b'], $this->found('Beta 2'), 'a word only in the item name, case ignored, two words each found');
        $this->assertSame(['tent-a'], $this->found('НАМЕТ  alfa'), 'every word must be found');
    }

    public function test_the_hidden_are_not_found(): void
    {
        $this->named('seen', 'Намет видимий');
        $this->named('hidden', 'Намет схований', published: false);

        $this->assertSame(['seen'], $this->found('намет'));
    }

    public function test_the_names_come_before_the_tags_and_categories(): void
    {
        $byTag = $this->named('by-tag', 'Щось інше');
        $byCategory = $this->named('by-category', 'Ще щось');
        $byName = $this->named('by-name', 'Туристичний казан');

        $tag = CatalogueTag::create([]);
        $tag->translations()->create(['locale' => 'uk', 'name' => 'казанок']);
        $tag->products()->attach([$byTag->id]);
        $this->category('pots', uk: 'Казани')->products()->attach([$byCategory->id => ['sort' => 0]]);

        $this->assertSame(['by-name', 'by-tag', 'by-category'], $this->found('казан'), 'the name hits first, then the rest by id');
        $this->assertSame(['by-name'], $this->found('казан тур'), 'a word that no name has is not made up from the tags');
    }

    public function test_a_percent_sign_and_an_underscore_are_what_a_person_typed(): void
    {
        $this->named('plain', 'Намет простий');
        $this->named('percent', 'Знижка 50% на намет');
        $this->named('under', 'Намет_спец');

        $this->assertSame(['percent'], $this->found('%'), '% is not "anything"');
        $this->assertSame(['under'], $this->found('_'), '_ is not "any one character"');
        $this->assertSame([], $this->found('н_мет'), '_ in the middle does not stand for а');
        $this->assertSame([], $this->found("'; drop table catalogue_products; --"));
        $this->assertSame(['plain', 'percent', 'under'], $this->found('намет'), 'the table is still there');
    }

    public function test_the_page_language_decides_which_text_is_read(): void
    {
        // Ukrainian text and Russian text of one product: each page reads its own language.
        $this->named('both', 'Намет Дельта', ru: 'Палатка Дельта');
        // A product that only has Russian text: the Ukrainian page prints that text, so it finds it too.
        $only = CatalogueProduct::create(['slug' => 'only-ru', 'is_rentable' => true, 'servicing_days' => 1, 'is_published' => true]);
        $only->translations()->create(['locale' => 'ru', 'name' => 'Рюкзак Эпсилон']);

        $this->assertSame(['only-ru'], $this->found('Рюкзак'), 'a Ukrainian query does not lose a product that has only Russian text');
        $this->assertSame([], $this->found('Палатка'), 'the Russian word of a product that has a Ukrainian name is not read on the Ukrainian page');
        $this->assertSame(['both'], $this->found('Палатка', '/ru'));
        $this->assertSame([], $this->found('Намет', '/ru'));
        $this->assertSame(['only-ru'], $this->found('Рюкзак', '/ru'));
    }

    public function test_the_page_is_production_s_page(): void
    {
        $this->named('tent-a', 'Намет Alfa');
        $response = $this->get($this->at('/search/?query=%D0%BD%D0%B0%D0%BC%D0%B5%D1%82'))->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('<title>намет — Туристичний прокат Mandrivnyk у Києві — оренда спорядження</title>', $html);
        $this->assertStringContainsString('<h1>За запитом &quot;намет&quot;</h1>', $html);
        $this->assertStringContainsString('<meta name="robots" content="noindex,follow">', $html);
        $this->assertStringContainsString('<link rel="canonical" href="http://'.config('sites.prokat.host').'/search/">', $html);
        $this->assertStringContainsString('hreflang="ru" href="http://'.config('sites.prokat.host').'/ru/search/"', $html);
        $this->assertStringContainsString('href="http://'.config('sites.prokat.host').'/ru/search/?query=%D0%BD%D0%B0%D0%BC%D0%B5%D1%82" hreflang="ru"', $html, 'the language switch keeps the query');
        $this->assertStringContainsString('Знайдено товарів: 1', $html);

        $this->get($this->at('/ru/search/?query=zzz'))->assertOk()
            ->assertSee('<h1>По запросу &quot;zzz&quot;</h1>', false)->assertSee('Не найдено ни одного товара.');
    }

    public function test_nothing_found_says_so_in_words(): void
    {
        $this->named('tent-a', 'Намет Alfa');
        $html = $this->get($this->at('/search/?query=zzzqqq'))->assertOk()->getContent();

        $this->assertStringContainsString('<h1>За запитом &quot;zzzqqq&quot;</h1>', $html);
        $this->assertStringContainsString('<p>Не знайдено жодного товару.</p>', $html);
        $this->assertStringContainsString('Спробуйте коротше слово', $html);
        $this->assertStringNotContainsString('<ul class="products">', $html);
        $this->assertStringContainsString('<meta name="robots" content="noindex,follow">', $html);
    }

    public function test_an_empty_or_odd_query_is_a_page_not_an_error(): void
    {
        foreach (['/search/', '/search/?query=', '/search/?query=%20%20', '/search/?query[]=x&query[]=y', '/search/?query[a]=b', '/ru/search/'] as $path) {
            $html = $this->get($this->at($path))->assertOk()->getContent();
            $this->assertStringContainsString('<meta name="robots" content="noindex,follow">', $html, $path);
            $this->assertStringContainsString(str_starts_with($path, '/ru') ? 'Введите слово' : 'Введіть слово', $html, $path);
        }
    }

    public function test_the_query_is_printed_escaped_and_cut(): void
    {
        $html = $this->get($this->at('/search/?query='.rawurlencode('<script>alert(1)</script>')))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);

        $this->assertCount(ProductSearch::MAX_WORDS, ProductSearch::words('a b c d e f g h i j'));
        $this->assertSame(ProductSearch::MAX_LENGTH, mb_strlen(ProductSearch::words(str_repeat('ж', 500))[0]));
    }

    public function test_the_results_are_paged_and_the_query_survives_the_page_links(): void
    {
        config(['sites.prokat.per_page' => 2]);
        foreach (['a', 'b', 'c'] as $slug) {
            $this->named('tent-'.$slug, 'Намет '.$slug);
        }

        $this->assertSame(['tent-a', 'tent-b'], $this->found('намет'));
        $second = $this->get($this->at('/search/?query='.rawurlencode('намет').'&page=2'))->assertOk()->getContent();
        $this->assertStringContainsString('/product/tent-c/', $second);
        $this->assertStringNotContainsString('/product/tent-a/', $second);
        $this->assertStringContainsString('href="/search/?query=%D0%BD%D0%B0%D0%BC%D0%B5%D1%82"', $second, 'the link back to page one carries the word');
    }

    public function test_the_page_is_not_in_the_sitemap_and_is_not_a_static_page(): void
    {
        $this->named('tent-a', 'Намет Alfa');
        $sitemap = $this->get($this->at('/sitemap.xml'))->assertOk()->getContent();
        $this->assertStringNotContainsString('search', $sitemap);
        $this->assertStringContainsString('/product/tent-a/', $sitemap, 'the sitemap is not empty: it lists the product, and not the search');
    }

    public function test_every_page_has_the_field_in_the_header_and_a_search_page_keeps_the_word_in_it(): void
    {
        $html = $this->get($this->at('/favourites/'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<header>.*<nav aria-label="account">.*?</nav>\s*<form class="site-search" role="search" method="get" action="/search/">\s*<input class="site-search__field" type="search" name="query" value="" maxlength="100" autocomplete="off" placeholder="Пошук" aria-label="Пошук по сайту">\s*<button class="site-search__button" aria-label="Шукати"></button>\s*</form>\s*<nav aria-label="language">~s', $html), 'the field stands in the header, empty');

        // P-629 (the owner's review of 06.11): the home wears v3, whose search box invites in the kit's own
        // words. The address is the claim here, and it is the same one; the placeholder of the STOREFRONT's
        // own field is read above, on a page that still wears that frame.
        $ru = $this->get($this->at('/ru/'))->assertOk()->getContent();
        $this->assertStringContainsString('action="/ru/search/"', $ru);
        $this->assertStringContainsString('placeholder="Что берём в путешествие?"', $ru);
        $this->assertStringContainsString('placeholder="Поиск"', $this->get($this->at('/ru/favourites/'))->getContent());

        $kept = $this->get($this->at('/search/?query='.rawurlencode('"намет"')))->assertOk()->getContent();
        $this->assertStringContainsString('name="query" value="&quot;намет&quot;"', $kept);
        $this->assertStringContainsString('role="search"', $this->get($this->at('/favourites/'))->getContent(), 'and on a page that is not the catalogue');
    }
}
