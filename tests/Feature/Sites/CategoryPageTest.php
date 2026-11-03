<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Catalogue\CardPrices;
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
        preg_match_all('~<li[^>]*>\s*<a href="(?:/ru)?/product/([^"/]+)/"~', $block[1] ?? '', $m);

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
        // By their ADDRESSES, not by the words: the unpublished product's slug is «hidden», and since P-591 the
        // page carries a `hidden` attribute on the button the script shows - a word that says nothing about this
        // product. `listed()` above already reads the slugs the page printed, so the question is asked of those.
        $this->assertStringNotContainsString('/product/hidden/', $html);
        $this->assertStringNotContainsString('/product/stranger/', $html);
    }

    private function tariff(CatalogueProduct $product, array $tiers): void
    {
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 25, 'tier_count' => 14]);
        foreach ($tiers as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    /** @return string the markup of the one card of `$slug` */
    private function card(string $html, string $slug): string
    {
        preg_match('~<li[^>]*>\s*<a href="(?:/ru)?/product/'.preg_quote($slug, '~').'/"[^>]*>.*?</li>\s*(?=<li|</ul>)~s', $html, $m);

        return preg_replace('~\s+~', ' ', $m[0] ?? '');
    }

    public function test_the_row_shows_three_chips_the_deposit_of_the_main_variant_and_the_used_price_never_a_purchase(): void
    {
        $category = $this->category('prices');
        $product = $this->product('tent');
        $this->variant($product, 'new', '2449.00', sort: 0);
        $this->variant($product, 'used', '1800.40', sort: 1);
        $this->tariff($product, [1 => 150, 2 => 250, 3 => 330, 5 => 400, 7 => 500, 10 => 640, 14 => 870]);
        $this->link($category, $product);

        $uk = $this->card($this->get($this->at('/category/prices/'))->assertOk()->getContent(), 'tent');

        $this->assertStringContainsString('<th scope="row">за 2 дні (Weekend)</th><td>250 грн</td>', $uk);
        $this->assertStringContainsString('<th scope="row">за 5 днів</th><td>400 грн</td>', $uk);
        $this->assertStringContainsString('<th scope="row">за 10 днів</th><td>640 грн</td>', $uk);
        $this->assertSame(3, substr_count($uk, '<td>'), 'P-474: three chips (2, 5, 10) - days 1, 3, 7, 14 and the next-day rate are not on the row');
        foreach (['150 грн', '500 грн', '870', '1 доба', '7 діб'] as $absent) {
            $this->assertStringNotContainsString($absent, $uk, 'P-474: production\'s day and week chips are gone from the row');
        }
        $this->assertStringNotContainsString('rent-prices', $uk, 'the tile\'s list of four rates is not on the row');
        $this->assertStringContainsString('Застава: <span class="deposit__sum">1 800 грн</span> <span class="deposit__part">АБО <span class="deposit__name">вод. посв.</span> + 900 грн</span> <span class="deposit__part">АБО <span class="deposit__name">закорд. паспорт (біом.)</span> + 900 грн</span>', $uk, 'P-464: the used price, as legacy depositPrice - not the new 2 449; P-477 three lines, P-492 one text: the parts are the storefront\'s own words now, broken by CSS');
        $this->assertStringNotContainsString('+ гроші', $uk, 'P-477: the word is gone from the storefront');
        $this->assertStringContainsString('Купити б/у: 1 800 грн', $uk, 'the used variant, whole hryvnias');
        $this->assertStringNotContainsString('Купівля', $uk);
        $this->assertStringNotContainsString('.40', $uk);
        // P-622: the button wears the theme's class beside its own; what matters is unchanged - it leads to
        // the PRODUCT. «Купити» beside it does the same, and for the same reason: a purchase names a variant
        // (P-507), and a GET that filled the cart would do it from a crawler too.
        $this->assertStringContainsString('<a class="btn sn-button" href="/product/tent/">Обрати дати</a>', $uk, 'the button leads to the product, nothing goes to the cart');
        $this->assertSame(0, substr_count($uk, '/cart/'), 'nothing on a row goes to the cart');
        $this->assertSame(1, substr_count($uk, 'Товар tent'), 'P-470: the name is printed once - production prints it twice for two screens of the old bootstrap');

        $ru = $this->card($this->get($this->at('/ru/category/prices/'))->assertOk()->getContent(), 'tent');
        $this->assertStringContainsString('Залог: <span class="deposit__sum">1 800 грн</span> <span class="deposit__part">ИЛИ <span class="deposit__name">вод. права</span> + 900 грн</span> <span class="deposit__part">ИЛИ <span class="deposit__name">загр. паспорт (биом.)</span> + 900 грн</span>', $ru, 'P-477: three lines in Russian too');
        $this->assertStringContainsString('Купить б/у: 1 800 грн', $ru);
        $this->assertStringContainsString('<th scope="row">за 2 дня (Weekend)</th><td>250 грн</td>', $ru);
        $this->assertStringContainsString('<th scope="row">за 10 дней</th><td>640 грн</td>', $ru);
        $this->assertStringContainsString('>Выбрать даты</a>', $ru);
        $this->assertStringNotContainsString('Покупка', $ru);
    }

    public function test_the_deposit_follows_the_linked_main_variant_and_the_used_line_needs_a_used_variant(): void
    {
        $category = $this->category('mains');
        $product = $this->product('linked');
        $this->variant($product, 'new', '5000.00', sort: 0);
        $this->variant($product, 'new', '7000.00', sort: 1);
        $product->update(['main_variant_id' => $product->variants()->where('price', 7000)->value('id')]);
        $none = $this->product('no-price');
        $this->variant($none, 'new', null);
        $bare = $this->product('bare');
        foreach ([$product, $none, $bare] as $one) {
            $this->link($category, $one);
        }

        $html = $this->get($this->at('/category/mains/'))->assertOk()->getContent();

        $linked = $this->card($html, 'linked');
        $this->assertStringContainsString('Застава: <span class="deposit__sum">5 000 грн</span> <span class="deposit__part">АБО <span class="deposit__name">вод. посв.</span> + 2 500 грн</span>', $linked, 'P-464: no used variant - the first new one, as the order takes it, not the linked main');
        $this->assertStringNotContainsString('Купити б/у', $linked, 'no used variant, no line - not the deposit number repeated');
        $this->assertStringNotContainsString('rent-prices', $linked, 'no tariff, no rates');
        foreach (['no-price', 'bare'] as $slug) {
            $card = $this->card($html, $slug);
            $this->assertStringNotContainsString('Застава', $card);
            $this->assertStringNotContainsString('грн', $card, 'no number is printed as zero');
        }
        $this->assertSame(0, substr_count($html, 'Купівля'));
    }

    /**
     * P-474: a chip is printed only for a rate above zero, and the block stands on the tiers the row PRINTS (2, 5, 10) - a product with no
     * day-1 price still shows its chips; a product with none of the three gets the phone sentence, even where it has day 1, 7 and 14.
     */
    public function test_a_chip_is_printed_only_for_a_rate_above_zero_and_the_block_stands_on_the_tiers_the_row_prints(): void
    {
        $category = $this->category('gaps');
        $gappy = $this->product('gappy');
        $this->tariff($gappy, [1 => 100, 5 => 350, 14 => 900]);
        $noDay = $this->product('no-day');
        $this->tariff($noDay, [2 => 300, 7 => 700, 10 => 800]);
        $oldThree = $this->product('old-three');
        $this->tariff($oldThree, [1 => 100, 7 => 700, 14 => 900]);
        $bare = $this->product('bare-row');
        foreach ([$gappy, $noDay, $oldThree, $bare] as $one) {
            $this->link($category, $one);
        }

        $html = $this->get($this->at('/category/gaps/'))->assertOk()->getContent();

        $one = $this->card($html, 'gappy');
        $this->assertSame(1, substr_count($one, '<td>'), 'one tier of the three: one chip, no dash, no zero');
        $this->assertStringContainsString('<th scope="row">за 5 днів</th><td>350 грн</td>', $one);
        $this->assertStringNotContainsString('—', $one);

        $two = $this->card($html, 'no-day');
        $this->assertSame(2, substr_count($two, '<td>'), 'no day-1 price, and the chips are still there');
        $this->assertStringContainsString('<th scope="row">за 2 дні (Weekend)</th><td>300 грн</td>', $two);
        $this->assertStringContainsString('<th scope="row">за 10 днів</th><td>800 грн</td>', $two);
        $this->assertStringNotContainsString('уточнюйте', $two);

        foreach (['old-three', 'bare-row'] as $slug) {
            $row = $this->card($html, $slug);
            $this->assertStringNotContainsString('<td>', $row, $slug.': none of 2, 5, 10 - no chips');
            $this->assertStringContainsString('Вартість оренди уточнюйте за телефоном <a href="tel:', $row, $slug);
            $this->assertStringContainsString('>Обрати дати</a>', $row, $slug.': the button stays');
        }
    }

    /** P-474: both views name their three (2, 5, 10); day 1 and 2 stay in `rates` for the SEO sentence, and 7 and 14 are nowhere. */
    public function test_the_data_keeps_day_one_and_two_for_the_seo_and_names_the_three_that_are_shown(): void
    {
        $product = $this->product('tiled');
        $this->tariff($product, [1 => 150, 2 => 250, 5 => 400, 7 => 500, 10 => 640, 14 => 870]);
        $prices = CardPrices::of($product->fresh(['tariff.tiers', 'variants']));

        $this->assertSame([1 => 150, 2 => 250, 5 => 400, 10 => 640], $prices['rates']);
        $this->assertSame([2 => 250, 5 => 400, 10 => 640], $prices['shown']);
    }

    /** P-474: the tile (the search still lists tiles) prints three lines, short labels, the weekend star with its note; no 1, 7, 14. */
    public function test_the_tile_prints_the_three_shown_rates_with_short_labels_and_a_product_without_any_has_no_block(): void
    {
        $tiled = $this->product('tiled');
        $this->tariff($tiled, [1 => 150, 2 => 250, 5 => 400, 7 => 500, 10 => 640, 14 => 870]);
        $old = $this->product('old-three');
        $this->tariff($old, [1 => 100, 7 => 700, 14 => 900]);

        foreach ([$tiled, $old] as $one) {
            $one->unsetRelation('tariff');
        }
        app()->setLocale('uk');
        $html = view('sites.prokat.partials.product-card', [
            'product' => ['id' => (int) $tiled->id, 'name' => 'T', 'url' => '/product/tiled/', 'image' => null, 'prices' => CardPrices::of($tiled->fresh(['tariff.tiers', 'variants']))],
        ])->render();
        $html = preg_replace('~\s+~', ' ', $html);

        $this->assertSame(3, substr_count($html, '<dt'));
        $this->assertStringContainsString('>за 2* дні</dt> <dd>250 грн</dd>', $html);
        // P-474: the mark sits on the NUMBER and keeps the tooltip it had - the asterisk is about the weekend, not about the unit.
        $this->assertStringContainsString('<dt title="'.e(__('sites.price_table.weekend_note')).'">за 2* дні</dt>', $html);
        $this->assertStringContainsString('>за 5 днів</dt> <dd>400 грн</dd>', $html);
        $this->assertStringContainsString('>за 10 днів</dt> <dd>640 грн</dd>', $html);
        $this->assertStringNotContainsString('за 1 день', $html);
        $this->assertStringNotContainsString('870', $html);

        // P-474, owner 26.10: the unit is spelled out, so the Russian forms are worth a line of their own - nothing else reads them.
        app()->setLocale('ru');
        $ru = preg_replace('~\s+~', ' ', view('sites.prokat.partials.product-card', [
            'product' => ['id' => (int) $tiled->id, 'name' => 'T', 'url' => '/product/tiled/', 'image' => null, 'prices' => CardPrices::of($tiled->fresh(['tariff.tiers', 'variants']))],
        ])->render());
        $this->assertStringContainsString('>за 2* дня</dt> <dd>250 грн</dd>', $ru);
        $this->assertStringContainsString('>за 5 дней</dt> <dd>400 грн</dd>', $ru);
        app()->setLocale('uk');

        $bare = preg_replace('~\s+~', ' ', view('sites.prokat.partials.product-card', [
            'product' => ['id' => (int) $old->id, 'name' => 'T', 'url' => '/product/old/', 'image' => null, 'prices' => CardPrices::of($old->fresh(['tariff.tiers', 'variants']))],
        ])->render());
        $this->assertStringNotContainsString('rent-prices', $bare, 'only 1, 7 and 14: nothing the tile prints, so no empty block');
    }

    public function test_a_row_prints_the_weight_from_the_characteristics_in_a_fixed_order_and_nothing_where_there_is_none(): void
    {
        $category = $this->category('weights');
        $kg = $this->weighed('ves', 'Вага', 'kg', 'kg');
        $text = $this->weighed('ves1', 'Вага', null, null);
        $second = $this->weighed('weight', 'Вага', 'kg', 'kg');
        $without = $this->weighed('ves_bez_kolyshkov_i_upakovki_', 'Вага (без кілочків та упаковки)', 'kg', 'kg');

        $cases = [
            'w-two' => [[$kg, '3.74 kg', 3.74], [$without, '3.25 kg', 3.25]],
            'w-grams' => [[$kg, '200 g', 0.2]],
            'w-second' => [[$second, '540 g', 0.54]],
            'w-text' => [[$text, 'M: 140 г, L: 170 г (з чохлом)', null]],
            'w-only-without' => [[$without, '3.25 kg', 3.25]],
            'w-all' => [[$text, 'M: 1 г', null], [$second, '9 kg', 9.0], [$kg, '1.5 kg', 1.5]],
            'w-second-text' => [[$text, 'M: 1 г', null], [$second, '9 kg', 9.0]],
            'w-none' => [],
        ];
        foreach ($cases as $slug => $values) {
            $product = $this->product($slug);
            $this->link($category, $product);
            foreach ($values as [$attribute, $label, $numeric]) {
                $option = CatalogueAttributeValueOption::firstOrCreate(['catalogue_attribute_id' => $attribute->id, 'value' => $label], ['value_numeric' => $numeric]);
                CatalogueAttributeValue::create(['catalogue_product_id' => $product->id, 'catalogue_attribute_id' => $attribute->id, 'catalogue_attribute_value_option_id' => $option->id, 'sort' => 0]);
            }
        }

        $html = $this->get($this->at('/category/weights/'))->assertOk()->getContent();

        $this->assertStringContainsString('Вага: 3,74 кг', $this->card($html, 'w-two'), '`ves` first, and its dot is the language\'s comma');
        $this->assertStringNotContainsString('3,25', $this->card($html, 'w-two'), 'the weight without pegs is a different weight');
        $this->assertStringContainsString('Вага: 1,5 кг', $this->card($html, 'w-all'), 'all three: `ves` wins, whatever the order they were written in');
        $this->assertStringContainsString('Вага: 9 кг', $this->card($html, 'w-second-text'), '`weight` before the text `ves1`');
        $this->assertStringContainsString('Вага: 0,2 кг', $this->card($html, 'w-grams'), 'the number is kg, whatever unit the option was entered in');
        $this->assertStringContainsString('Вага: 0,54 кг', $this->card($html, 'w-second'));
        $this->assertStringContainsString('Вага: M: 140 г, L: 170 г</p>', $this->card($html, 'w-text'), 'a text is printed as it is, with the bracket cut off as production does');
        $this->assertStringNotContainsString('Вага', $this->card($html, 'w-only-without'));
        $this->assertStringNotContainsString('Вага', $this->card($html, 'w-none'), 'no weight - no line, not "0" and not a dash');
        $this->assertStringContainsString('Вес: 3,74 кг', $this->card($this->get($this->at('/ru/category/weights/'))->getContent(), 'w-two'));
    }

    private function weighed(string $code, string $name, ?string $unit, ?string $_): CatalogueAttribute
    {
        $attribute = CatalogueAttribute::create(['code' => $code, 'value_type' => $unit === null ? 'varchar' : 'dimension.weight', 'unit' => $unit, 'status' => 'public', 'sort' => 0]);
        $attribute->translations()->create(['locale' => 'uk', 'name' => $name]);

        return $attribute;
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

        // P-620: the owner's design shows the subcategories as CHIPS - the names, and no pictures. The set
        // and the order are what they were; the pictures are the loss the card names.
        preg_match('~<nav class="ct-chips"[^>]*>(.*?)</nav>~s', $html, $block);
        preg_match_all('~href="/category/([^"/]+)/"~', $block[1], $m);
        $this->assertSame(['first-child', 'kept'], $m[1]);
        $this->assertStringContainsString('Залишена', $block[1]);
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
