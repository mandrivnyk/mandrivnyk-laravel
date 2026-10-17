<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Sites\Support\PageLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-305: the category page of the rental storefront. Every test goes through a real HTTP request
 * (`$this->get`) - the route, the middleware and the trailing slash are part of what is checked.
 */
class CategoryPageTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private int $sort = 0;

    private function link(CatalogueCategory $category, CatalogueProduct $product, ?int $sort = null): void
    {
        $category->products()->attach($product->id, ['sort' => $sort ?? $this->sort++]);
    }

    private function variant(CatalogueProduct $product, string $condition, ?string $price, bool $available = true, int $sort = 0): void
    {
        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => $condition, 'price' => $price,
            'is_available' => $available, 'sort' => $sort,
        ]);
    }

    /**
     * @return list<string> product slugs, in the order the page lists them
     */
    private function listed(string $html): array
    {
        preg_match('~<ul class="products">(.*?)</ul>~s', $html, $block);
        preg_match_all('~href="(?:/ru)?/product/([^"/]+)/"~', $block[1] ?? '', $m);

        return $m[1];
    }

    public function test_it_lists_the_published_products_of_the_category_in_the_order_of_the_link_with_a_price_from_the_variants(): void
    {
        $category = $this->category('tents');
        $second = $this->product('second', uk: 'Другий');
        $first = $this->product('first', uk: 'Перший');
        $hidden = $this->product('hidden', published: false);
        $stranger = $this->product('stranger');
        $this->link($category, $second, 5);
        $this->link($category, $first, 1);
        $this->link($category, $hidden, 2);
        $this->link($this->category('other'), $stranger, 0);

        $html = $this->get($this->at('/category/tents/'))->assertOk()->getContent();

        $this->assertSame(['first', 'second'], $this->listed($html));
        $this->assertStringContainsString('Перший', $html);
        $this->assertStringNotContainsString('hidden', $html);
        $this->assertStringNotContainsString('stranger', $html);
    }

    public function test_the_price_is_the_used_variants_else_the_first_new_one_in_whole_hryvnias_and_absent_without_variants(): void
    {
        $category = $this->category('prices');
        $used = $this->product('used-priced');
        $this->variant($used, 'new', '9000.00');
        $this->variant($used, 'used', '1234.50', sort: 1);
        $onlyNew = $this->product('only-new');
        $this->variant($onlyNew, 'new', '2500.00');
        $none = $this->product('no-variants');
        foreach ([$used, $onlyNew, $none] as $product) {
            $this->link($category, $product);
        }

        $html = $this->get($this->at('/category/prices/'))->assertOk()->getContent();

        $this->assertStringContainsString('Купівля: 1 235 грн', $html);
        $this->assertStringContainsString('Купівля: 2 500 грн', $html);
        $this->assertStringNotContainsString('9 000', $html);
        $this->assertSame(2, substr_count($html, 'Купівля:'), 'the product without variants shows no price');
        $this->assertStringNotContainsString('.50', $html);
        $this->assertStringNotContainsString('0 грн', str_replace(['1 235 грн', '2 500 грн'], '', $html));
    }

    public function test_a_product_is_drawn_with_the_picture_component_and_its_name_as_the_alt(): void
    {
        $category = $this->category('pictures');
        $product = $this->product('with-photo', uk: 'Намет із фото');
        CatalogueImage::create(['catalogue_product_id' => $product->id, 'path' => 'catalogue/9/photo.jpg', 'original_filename' => 'photo.jpg', 'ext' => 'jpg', 'size' => 1, 'width' => 1000, 'height' => 700, 'sort' => 0]);
        $this->link($category, $product);

        $html = $this->get($this->at('/category/pictures/'))->assertOk()->getContent();

        $this->assertStringContainsString('<source type="image/avif" srcset=', $html);
        $this->assertStringContainsString('photo-160.avif 160w', $html);
        $this->assertStringContainsString('alt="Намет із фото"', $html);
        $this->assertStringContainsString('loading="lazy"', $html);
    }

    public function test_products_of_subcategories_join_only_a_category_that_asks_for_them_and_each_product_once(): void
    {
        $parent = $this->category('parent');
        $parent->update(['includes_subcategory_products' => true]);
        $child = $this->category('child');
        $child->update(['parent_id' => $parent->id]);
        $grandchild = $this->category('grandchild', active: false);
        $grandchild->update(['parent_id' => $child->id]);

        $own = $this->product('own');
        $inChild = $this->product('in-child');
        $deep = $this->product('deep');
        $both = $this->product('both');
        $this->link($parent, $own);
        $this->link($child, $inChild);
        $this->link($grandchild, $deep);
        $this->link($parent, $both);
        $this->link($child, $both);

        $this->assertEqualsCanonicalizing(
            ['own', 'in-child', 'deep', 'both'],
            $this->listed($this->get($this->at('/category/parent/'))->assertOk()->getContent()),
            'a descendant is followed at any depth, and an inactive one is not skipped - as legacy does',
        );
        $this->assertSame(4, count(array_unique($this->listed($this->get($this->at('/category/parent/'))->getContent()))));

        $this->assertEqualsCanonicalizing(['in-child', 'both'], $this->listed($this->get($this->at('/category/child/'))->getContent()), 'the flag is off on the child: its own descendants do not join');

        $child->update(['includes_subcategory_products' => false]);
        $parent->update(['includes_subcategory_products' => false]);
        $this->assertEqualsCanonicalizing(['own', 'both'], $this->listed($this->get($this->at('/category/parent/'))->getContent()), 'the flag off: only the category own products');
    }

    public function test_subcategories_are_the_direct_active_children_with_their_pictures_and_the_closed_ones_are_left_out(): void
    {
        $parent = $this->category('prokat-gornolyzhnogo-snaryazheniya-Kiev');
        $kept = $this->category('kept', uk: 'Залишена');
        $kept->update(['parent_id' => $parent->id, 'sort' => 2]);
        $first = $this->category('first-child', uk: 'Перша');
        $first->update(['parent_id' => $parent->id, 'sort' => 1]);
        $off = $this->category('off-child', active: false);
        $off->update(['parent_id' => $parent->id]);
        $closed = $this->category('arenda-odezhdy-dlya-lyzh-i-snouborda-Kiev');
        $closed->update(['parent_id' => $parent->id]);
        $nested = $this->category('nested');
        $nested->update(['parent_id' => $kept->id]);
        CatalogueCategoryImage::create(['catalogue_category_id' => $kept->id, 'path' => 'catalogue/categories/1/pic.jpg', 'original_filename' => 'pic.jpg', 'ext' => 'jpg', 'size' => 1, 'width' => 200, 'height' => 200, 'source' => 'derivative']);

        $html = $this->get($this->at('/category/prokat-gornolyzhnogo-snaryazheniya-Kiev/'))->assertOk()->getContent();

        preg_match('~<ul class="subcategories">(.*?)</ul>~s', $html, $block);
        preg_match_all('~href="/category/([^"/]+)/"~', $block[1], $m);
        $this->assertSame(['first-child', 'kept'], $m[1]);
        $this->assertStringContainsString('pic-160.avif', $block[1]);
        $this->assertStringContainsString('alt="Залишена"', $block[1]);
        $this->assertStringNotContainsString('This category', $html);
    }

    public function test_the_first_page_holds_thirty_and_the_second_page_canonical_and_hreflang_carry_the_page(): void
    {
        $category = $this->category('big');
        foreach (range(1, 31) as $n) {
            $this->link($category, $this->product(sprintf('p%02d', $n)));
        }

        $first = $this->get($this->at('/category/big/'))->assertOk()->assertDontSee('noindex', false);
        $this->assertCount(30, $this->listed($first->getContent()));
        $this->assertStringContainsString('<link rel="canonical" href="'.$this->at('/category/big/').'">', $first->getContent());
        $this->assertStringContainsString('href="/category/big/?page=2"', $first->getContent());

        $second = $this->get($this->at('/category/big/?page=2'))->assertOk()->assertDontSee('noindex', false);
        $this->assertSame(['p31'], $this->listed($second->getContent()));
        foreach ([
            '<link rel="canonical" href="'.$this->at('/category/big/?page=2').'">',
            '<link rel="alternate" hreflang="uk" href="'.$this->at('/category/big/?page=2').'">',
            '<link rel="alternate" hreflang="ru" href="'.$this->at('/ru/category/big/?page=2').'">',
            '<link rel="alternate" hreflang="x-default" href="'.$this->at('/category/big/?page=2').'">',
        ] as $line) {
            $this->assertStringContainsString($line, $second->getContent());
        }

        $ru = $this->get($this->at('/ru/category/big/?page=2'))->assertOk();
        $this->assertStringContainsString('<link rel="canonical" href="'.$this->at('/ru/category/big/?page=2').'">', $ru->getContent());
    }

    public function test_a_page_past_the_last_one_is_a_301_to_the_address_without_the_page_and_keeps_other_parameters(): void
    {
        $category = $this->category('few');
        $this->link($category, $this->product('only'));

        $this->get($this->at('/category/few/?page=2'))->assertStatus(301)->assertRedirect($this->at('/category/few/'));
        $this->get($this->at('/category/few/?page=9&utm=x'))->assertStatus(301)->assertRedirect($this->at('/category/few/?utm=x'));
        $this->get($this->at('/ru/category/few/?page=3'))->assertStatus(301)->assertRedirect($this->at('/ru/category/few/'));
        $this->get($this->at('/category/few/?page=0'))->assertOk();
        $this->get($this->at('/category/few/?page=-4'))->assertOk();
        $this->get($this->at('/category/few/?page=abc'))->assertOk();
    }

    public function test_only_a_bare_page_from_two_up_stays_indexable_any_other_query_is_noindex_follow_with_the_canonical_kept(): void
    {
        $category = $this->category('idx');
        foreach (range(1, 61) as $n) {
            $this->link($category, $this->product("q{$n}"));
        }

        $this->get($this->at('/category/idx/?page=3'))->assertOk()->assertDontSee('noindex', false);

        foreach (['?page=1', '?sort=price', '?page=2&sort=price', '?utm=x'] as $query) {
            $html = $this->get($this->at('/category/idx/'.$query))->assertOk()->getContent();
            $this->assertStringContainsString('<meta name="robots" content="noindex,follow">', $html, $query);
        }

        $html = $this->get($this->at('/category/idx/?page=2&sort=price'))->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.$this->at('/category/idx/?page=2').'">', $html);
        $html = $this->get($this->at('/category/idx/?sort=price'))->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.$this->at('/category/idx/').'">', $html);
    }

    public function test_page_links_follow_legacy_wa_pagination(): void
    {
        $labels = static fn (array $items) => array_map(static fn (array $i) => $i['label'], $items);

        $this->assertSame([], PageLinks::for(1, 1, '/c/', []));
        $this->assertSame(['1', '2', '3', '→'], $labels(PageLinks::for(3, 1, '/c/', [])));
        $this->assertSame(['←', '1', '...', '4', '5', '6', '...', '9', '→'], $labels(PageLinks::for(9, 5, '/c/', [])));
        $this->assertSame(['←', '1', '2', '3', '4', '...', '9', '→'], $labels(PageLinks::for(9, 3, '/c/', [])));

        $links = PageLinks::for(4, 2, '/c/', ['page' => 2, 'a' => 'b c']);
        $this->assertSame('/c/?a=b+c', $links[0]['url'], 'back to page one has no page parameter, other parameters stay');
        $this->assertSame('/c/?page=3&a=b+c', $links[3]['url']);
        $this->assertTrue($links[2]['selected']);
    }

    public function test_a_category_without_a_description_is_a_whole_page_and_with_one_it_shows_on_the_first_page_only_with_h1_turned_to_h2(): void
    {
        $bare = $this->category('bare');
        $this->link($bare, $this->product('in-bare'));
        $html = $this->get($this->at('/category/bare/'))->assertOk()->getContent();
        $this->assertStringContainsString('<h1>Категорія bare</h1>', $html);
        $this->assertStringNotContainsString('category-description', $html);
        $this->assertStringContainsString('</html>', $html);

        $with = $this->category('with');
        $with->translations()->where('locale', 'uk')->update(['description' => '<h1>Заголовок</h1><p>Текст</p>']);
        foreach (range(1, 31) as $n) {
            $this->link($with, $this->product("w{$n}"));
        }
        $first = $this->get($this->at('/category/with/'))->getContent();
        $this->assertStringContainsString('<div class="category-description"><h2>Заголовок</h2><p>Текст</p></div>', $first);
        $this->assertSame(1, substr_count($first, '<h1'));
        $this->assertStringNotContainsString('category-description', $this->get($this->at('/category/with/?page=2'))->getContent());

        $this->assertStringNotContainsString('Текст', $this->get($this->at('/ru/category/with/'))->getContent(), 'no description in a language it was not written in');
    }

    public function test_an_empty_category_says_so_and_a_category_with_only_subcategories_does_not(): void
    {
        $empty = $this->category('nothing');
        $this->get($this->at('/category/nothing/'))->assertOk()->assertSee('У цій категорії ще немає товарів.');
        $this->get($this->at('/ru/category/nothing/'))->assertOk()->assertSee('В этой категории пока нет товаров.');

        $this->category('holder');
        $this->category('inside')->update(['parent_id' => CatalogueCategory::where('slug', 'holder')->value('id')]);
        $this->get($this->at('/category/holder/'))->assertOk()->assertDontSee('ще немає товарів');
    }

    public function test_the_two_closed_categories_answer_301_to_their_parent_in_the_language_asked_and_never_200(): void
    {
        $skis = $this->category('prokat-gornolyzhnogo-snaryazheniya-Kiev');
        $climb = $this->category('prokat-alpinistskogo-snaryazheniya-Kiev');
        $this->category('arenda-odezhdy-dlya-lyzh-i-snouborda-Kiev')->update(['parent_id' => $skis->id]);
        $this->category('prokat-ledorubov-Kiev')->update(['parent_id' => $climb->id]);

        $this->get($this->at('/category/arenda-odezhdy-dlya-lyzh-i-snouborda-Kiev/'))->assertStatus(301)->assertRedirect($this->at('/category/prokat-gornolyzhnogo-snaryazheniya-Kiev/'));
        $this->get($this->at('/ru/category/prokat-ledorubov-Kiev/'))->assertStatus(301)->assertRedirect($this->at('/ru/category/prokat-alpinistskogo-snaryazheniya-Kiev/'));
        $this->get($this->at('/category/prokat-ledorubov-kiev/'))->assertStatus(301)->assertRedirect($this->at('/category/prokat-alpinistskogo-snaryazheniya-Kiev/'));
        $this->get($this->at('/category/prokat-gornolyzhnogo-snaryazheniya-Kiev/'))->assertOk();
    }

    public function test_a_category_is_a_404_when_it_or_any_ancestor_is_inactive(): void
    {
        $root = $this->category('root-off', active: false);
        $mid = $this->category('mid-on');
        $mid->update(['parent_id' => $root->id]);
        $leaf = $this->category('leaf-on');
        $leaf->update(['parent_id' => $mid->id]);
        $this->category('self-off', active: false);

        foreach (['/category/mid-on/', '/category/leaf-on/', '/ru/category/leaf-on/', '/category/self-off/'] as $path) {
            $this->get($this->at($path))->assertNotFound();
        }

        $root->update(['is_active' => true]);
        $this->get($this->at('/category/leaf-on/'))->assertOk();
    }

    public function test_the_category_page_never_prints_the_stock_of_the_park(): void
    {
        $category = $this->category('stock');
        $product = $this->product('counted');
        $product->update(['fleet_capacity' => 4417]);
        $this->variant($product, 'used', '100.00');
        $this->link($category, $product);

        $html = $this->get($this->at('/category/stock/'))->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('~(?<!\d)4417(?!\d)~', $html);
        $this->assertStringNotContainsString('data-stock', $html);
        $this->assertStringNotContainsStringIgnoringCase('instock', $html);
    }
}
