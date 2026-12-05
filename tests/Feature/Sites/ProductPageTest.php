<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeTranslation;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueAttributeValueOptionTranslation;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductType;
use App\Modules\Rental\Models\CatalogueProductTypeTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Support\Sites\StorefrontLook;
use Tests\TestCase;

/**
 * P-306: the product page of the rental storefront. Every test goes through a real HTTP request
 * (`$this->get`): the route, the middleware and the trailing slash are part of what is checked.
 * What the page must never print - the park - is the business of
 * `AvailabilityStaysBehindTheBackendTest`.
 */
class ProductPageTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private int $seq = 0;

    private function page(CatalogueProduct $product, string $locale = 'uk'): string
    {
        return $this->get($this->at(($locale === 'ru' ? '/ru' : '').'/product/'.$product->slug.'/'))->assertOk()->getContent();
    }

    private function image(CatalogueProduct $product, int $sort, ?int $width, string $name): CatalogueImage
    {
        return CatalogueImage::create([
            'catalogue_product_id' => $product->id, 'path' => "catalogue/{$product->id}/{$name}.jpg", 'original_filename' => "{$name}.jpg", 'ext' => 'jpg',
            'width' => $width, 'height' => $width === null ? null : (int) ($width / 2), 'sort' => $sort,
        ]);
    }

    private function variant(CatalogueProduct $product, string $condition, ?string $price, ?string $article = null, ?string $name = null, int $sort = 0): CatalogueProductVariant
    {
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => $condition, 'price' => $price,
            'article' => $article, 'is_available' => true, 'sort' => $sort,
        ]);
        if ($name !== null) {
            $variant->translations()->create(['locale' => 'uk', 'name' => $name]);
            $variant->translations()->create(['locale' => 'ru', 'name' => $name.' (ru)']);
        }

        return $variant;
    }

    private function type(string $uk = 'Намети', string $ru = 'Палатки'): CatalogueProductType
    {
        $type = CatalogueProductType::create(['code' => 'type-'.++$this->seq, 'sort' => 1]);
        CatalogueProductTypeTranslation::create(['catalogue_product_type_id' => $type->id, 'locale' => 'uk', 'name' => $uk]);
        CatalogueProductTypeTranslation::create(['catalogue_product_type_id' => $type->id, 'locale' => 'ru', 'name' => $ru]);

        return $type;
    }

    private function attribute(CatalogueProductType $type, string $uk, string $ru, array $extra = [], bool $link = true): CatalogueAttribute
    {
        $attribute = CatalogueAttribute::create(array_merge([
            'code' => 'attr-'.++$this->seq, 'value_type' => AttributeValueType::Varchar, 'is_selectable' => true,
            'is_multiple' => true, 'status' => AttributeStatus::Public, 'sort' => $this->seq,
        ], $extra));
        CatalogueAttributeTranslation::create(['catalogue_attribute_id' => $attribute->id, 'locale' => 'uk', 'name' => $uk]);
        CatalogueAttributeTranslation::create(['catalogue_attribute_id' => $attribute->id, 'locale' => 'ru', 'name' => $ru]);
        if ($link) {
            $type->attributes()->attach($attribute->id, ['sort' => $this->seq]);
        }

        return $attribute;
    }

    private function give(CatalogueProduct $product, CatalogueAttribute $attribute, string $uk, string $ru, array $option = [], ?CatalogueProductVariant $variant = null): CatalogueAttributeValueOption
    {
        $this->seq++;
        $opt = CatalogueAttributeValueOption::create(array_merge(['catalogue_attribute_id' => $attribute->id, 'value' => $ru, 'sort' => $this->seq], $option));
        CatalogueAttributeValueOptionTranslation::create(['catalogue_attribute_value_option_id' => $opt->id, 'locale' => 'uk', 'value' => $uk]);
        CatalogueAttributeValueOptionTranslation::create(['catalogue_attribute_value_option_id' => $opt->id, 'locale' => 'ru', 'value' => $ru]);
        $this->giveAgain($product, $attribute, $opt, $variant);

        return $opt;
    }

    /**
     * The same option on another scope. The dictionary of values is unique per `(attribute_id, value)`
     * (ADR 0022 - that uniqueness is what keeps the domains apart), so a product and its variant
     * carrying the same value carry the SAME option, as product 32 does on dev. P-646's fixture needs
     * that shape and cannot get it from a second `give()` with the same text.
     */
    private function giveAgain(CatalogueProduct $product, CatalogueAttribute $attribute, CatalogueAttributeValueOption $option, ?CatalogueProductVariant $variant = null): void
    {
        CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id, 'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id, 'catalogue_product_variant_id' => $variant?->id, 'sort' => ++$this->seq,
        ]);
    }

    /** @return list<string> the text of every characteristic value, as a person reads it */
    /** P-519: the «Характеристики» tab is the ONE place of the characteristics. */
    private function specsTab(string $html): string
    {
        preg_match('~<div class="tabs__panel tabs__panel--specs">.*?</div>\s*<div class="tabs__panel tabs__panel--reviews">~s', $html, $m);

        return $m[0] ?? '';
    }

    private function values(string $html): array
    {
        preg_match_all('~<li class="attribute-value">(.*?)</li>~s', $html, $m);

        return array_map(fn (string $t) => trim(preg_replace('/\s+/u', ' ', strip_tags($t))), $m[1]);
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', strip_tags($html)));
    }

    public function test_it_answers_200_with_its_own_canonical_and_hreflang_in_both_languages(): void
    {
        $product = $this->product('tent-one', uk: 'Намет', ru: 'Палатка');

        $uk = $this->page($product);
        $ru = $this->page($product, 'ru');

        // P-590: the heading carries the product's id for the guest lists, so it is matched with its attributes.
        $this->assertMatchesRegularExpression('~<h1 data-product="\d+">Намет</h1>~u', $uk);
        $this->assertMatchesRegularExpression('~<h1 data-product="\d+">Палатка</h1>~u', $ru);
        $this->assertStringContainsString('<link rel="canonical" href="http://'.config('sites.prokat.host').'/product/tent-one/">', $uk);
        $this->assertStringContainsString('<link rel="canonical" href="http://'.config('sites.prokat.host').'/ru/product/tent-one/">', $ru);
        $this->assertStringContainsString('hreflang="x-default" href="http://'.config('sites.prokat.host').'/product/tent-one/"', $ru);
    }

    /**
     * P-322: the data may carry two spaces in a name ("Рюкзак  на прокат ..."). The heading, the page title and the
     * description say the same - one space - and the one place where it is done is `ProductPage::name()`.
     */
    public function test_a_name_with_a_doubled_space_prints_one_space_in_the_heading_and_the_title(): void
    {
        $product = $this->product('rucksack', uk: 'Рюкзак  на прокат Tramp', ru: 'Рюкзак  на прокат Tramp');

        $html = $this->page($product);

        $this->assertMatchesRegularExpression('~<h1 data-product="\d+">Рюкзак на прокат Tramp</h1>~u', $html);
        $this->assertStringContainsString('<title>Рюкзак на прокат Tramp у Києві | Mandrivnyk</title>', $html);
        $this->assertStringNotContainsString('Рюкзак  на', $html, 'a doubled space is printed nowhere on the page');
    }

    public function test_the_gallery_keeps_the_data_order_and_srcset_has_only_widths_that_exist(): void
    {
        $product = $this->product('gallery');
        $this->image($product, 2, 1000, 'second-wide');
        $this->image($product, 1, 300, 'first-narrow');
        $this->image($product, 3, 80, 'third-tiny');
        $this->image($product, 4, 4160, 'fourth-huge');

        $html = $this->page($product);

        preg_match_all('~<source type="image/jpeg" srcset="([^"]*)"~', $html, $sets);
        $this->assertCount(4, $sets[1]);
        $this->assertStringContainsString('first-narrow', $sets[1][0], 'sort decides the order, not the id');
        $this->assertStringContainsString('second-wide', $sets[1][1]);
        $this->assertStringContainsString('third-tiny', $sets[1][2]);
        $this->assertStringContainsString('fourth-huge', $sets[1][3]);

        // 300 px wide: only the 160 derivative exists. 1000: 160, 400, 800. 80: its own width.
        $this->assertSame(['160w'], $this->widths($sets[1][0]));
        $this->assertSame(['160w', '400w', '800w'], $this->widths($sets[1][1]));
        $this->assertSame(['80w'], $this->widths($sets[1][2]));
        $this->assertSame(['160w', '400w', '800w', '1600w'], $this->widths($sets[1][3]));

        $this->assertSame(3, substr_count($html, 'loading="lazy"'), 'the first picture is eager, the other three lazy');
    }

    /** @return list<string> */
    private function widths(string $srcset): array
    {
        return array_map(fn (string $candidate) => substr($candidate, strrpos($candidate, ' ') + 1), explode(', ', $srcset));
    }

    /** P-508: the deposit of a product page lives in the calculator's plate - its WORDS are the claim, not its markup. */
    private function depositText(string $html): string
    {
        preg_match('~<p class="deposit[^"]*">(.*?)</p>~s', $html, $m);

        return trim(preg_replace('/\s+/u', ' ', strip_tags($m[1] ?? '')));
    }

    public function test_the_top_lines_are_the_deposit_and_the_used_price_and_every_variant_shows_its_own(): void
    {
        $product = $this->product('priced');
        // P-570: a new row is printed only where it can be bought. 4 000 is cheaper than the used piece (held back) and
        // N-3 has no price: neither is a row any more. Two new ones with a stock and a sane price are.
        $this->variant($product, 'new', '4000.00', 'N-1', 'Синій', 0)->update(['stock' => 3]);
        $this->variant($product, 'used', '6600.00', null, 'Б/в чорний', 1);
        $this->variant($product, 'new', '7000.00', 'N-2', null, 2)->update(['stock' => 3]);
        $this->variant($product, 'new', '8000.00', null, 'Зелений', 3)->update(['stock' => 3]);
        $this->variant($product, 'new', null, 'N-3', null, 4)->update(['stock' => 3]);

        $html = $this->page($product);

        $this->assertStringContainsString('<span class="sale-offers__price">6 600 грн</span>', $html, 'P-507: the used price is a row of the one list - the b/v variant, not the cheapest (4 000) and not the first');
        $this->assertSame('Застава: 6 600 грн АБО вод. посв. + 3 300 грн АБО закорд. паспорт (біом.) + 3 300 грн', $this->depositText($html), 'P-464: the deposit is the used price (legacy depositPrice on the used price), not the new one (4 000)');
        $this->assertStringNotContainsString('Купівля', $html, 'P-338: the word is gone from the top block and from the variants column');
        // P-507: the table is gone and the ONE purchase list carries the same facts - the state as a word, the name and
        // the price - with the used piece FIRST and the new ones in data order. The article is no longer on the storefront
        // page: it was a column of that table, and the card let it go (it lives in the admin).
        preg_match('~<form[^>]*class="sale-offers".*?</form>~s', $html, $block);
        preg_match_all('~<label class="sale-offers__option.*?</label>~s', $block[0], $labels);
        $rows = array_map(function (string $label): array {
            foreach (['mark', 'name', 'price'] as $part) {
                preg_match('~sale-offers__'.$part.'">(.*?)</span>~s', $label, $m);
                $cells[] = trim($m[1] ?? '');
            }

            return $cells;
        }, $labels[0]);
        $this->assertSame([
            ['Б/в', 'чорний', '6 600 грн'],
            // no name of its own: the row falls back to the article, as the old table's column did
            ['Новий', 'N-2', '7 000 грн'],
            ['Новий', 'Зелений', '8 000 грн'],
        ], $rows, 'the used piece first, the new ones in data order; the held-back and the priceless are not rows (P-570)');
        $this->assertStringNotContainsString('4 000', $html, 'the held-back price is nowhere on the page');
    }

    public function test_a_product_with_only_new_variants_shows_the_first_new_price_and_none_shows_no_price(): void
    {
        $new = $this->product('only-new');
        $this->variant($new, 'new', '500.00', null, null, 1);
        $this->variant($new, 'new', '300.00', null, null, 2);
        $none = $this->product('no-variants');

        $html = $this->page($new);
        $this->assertSame('Застава: 500 грн АБО вод. посв. + 250 грн АБО закорд. паспорт (біом.) + 250 грн', $this->depositText($html));
        $this->assertStringNotContainsString('class="used"', $html, 'P-338: no used variant, so no "Купити б/у" - the label must not name a new price');
        $html = $this->page($none);
        $this->assertStringNotContainsString('class="deposit', $html);
        $this->assertStringNotContainsString('class="used"', $html);
        $this->assertStringNotContainsString('грн', $html);
        // P-459 (owner's return): the ONE section a page always has is the tabs - they hold the explanations of how
        // renting works and the reviews line, which belong to the page and not to the product. Everything that would
        // be empty is still absent: no tariff, no attributes, no related, no tags.
        foreach (['class="tariff"', 'class="attributes"', 'class="related', 'class="tags"'] as $empty) {
            $this->assertStringNotContainsString($empty, $html, 'no empty blocks: '.$empty);
        }
        $this->assertSame(1, substr_count($html, '<section'), 'and that one section is the tabs');
        $this->assertStringContainsString('Характеристик для цієї речі ми ще не записали', $html, 'a product with nothing says so instead of showing a hole');
        $this->assertStringNotContainsString('<ul class="gallery">', $html);
    }

    public function test_the_tariff_table_lists_the_priced_days_and_the_rate_past_the_last_step(): void
    {
        $product = $this->product('tariff');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 40, 'tier_count' => 14]);
        foreach ([1 => 100, 2 => 150, 3 => 190, 5 => 270] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        $html = $this->page($product);
        preg_match('~<section class="tariff">(.*?)</section>~s', $html, $block);
        preg_match_all('~<th scope="row">(.*?)</th>\s*<td>(.*?)</td>~s', $block[1], $rows, PREG_SET_ORDER);

        $this->assertSame([
            ['за 1 день', '100 грн'], ['за 2 дні', '150 грн'], ['за 3 дні', '190 грн'], ['за 5 днів', '270 грн'],
            ['За кожен наступний день', '40 грн'],
        ], array_map(fn (array $row) => [trim($row[1]), trim($row[2])], $rows), 'day 4 has no row, so it is not printed as a price');
        $this->assertStringContainsString('за 5 дней', $this->page($product, 'ru'));
    }

    public function test_a_tariff_without_steps_or_a_next_day_rate_prints_nothing_empty(): void
    {
        $noNext = $this->product('no-next');
        RentalTariff::create(['catalogue_product_id' => $noNext->id, 'currency' => 'UAH', 'price_next' => 0, 'tier_count' => 14])
            ->tiers()->create(['day' => 1, 'price' => 100]);
        // P-314: a tariff without a two-day step prints "за 0 грн" in the meta description (legacy keeps price_2 = 0 and so
        // does the snapshot); this test is about the visible page, so the fixture gives the step and the assertion stays.
        $noNext->tariff->tiers()->create(['day' => 2, 'price' => 105]);
        $empty = $this->product('empty-tariff');
        RentalTariff::create(['catalogue_product_id' => $empty->id, 'currency' => 'UAH', 'price_next' => 0, 'tier_count' => 14]);

        $html = $this->page($noNext);

        $this->assertStringContainsString('за 1 день', $html);
        $this->assertStringNotContainsString('наступний', $html, 'a next-day rate of 0 is no rate, not "0 грн"');
        $this->assertStringNotContainsString('0 грн', str_replace('100 грн', '', $html));
        $this->assertStringNotContainsString('class="tariff"', $this->page($empty));
    }

    public function test_a_product_without_a_tariff_shows_no_tariff_block_and_still_the_price(): void
    {
        $product = $this->product('cylinder');
        $this->variant($product, 'new', '126.00', 'UTRG-001');

        $html = $this->page($product);

        $this->assertStringNotContainsString('class="tariff"', $html);
        $this->assertSame('Застава: 126 грн АБО вод. посв. + 63 грн АБО закорд. паспорт (біом.) + 63 грн', $this->depositText($html));
    }

    public function test_the_deposit_block_matches_the_card_prints_no_rates_and_names_the_column_price(): void
    {
        $product = $this->product('deposit');
        $this->variant($product, 'new', '12182.00', 'N-1', null, 0);
        $this->variant($product, 'used', '8800.00', null, null, 1);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 40, 'tier_count' => 14]);
        foreach ([1 => 100, 2 => 150, 7 => 500, 14 => 900] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }

        $uk = $this->page($product);
        $ru = $this->page($product, 'ru');

        $this->assertSame('Застава: 8 800 грн АБО вод. посв. + 4 400 грн АБО закорд. паспорт (біом.) + 4 400 грн', $this->depositText($uk));
        $this->assertStringContainsString('<span class="sale-offers__price">8 800 грн</span>', $uk);
        $this->assertSame('Залог: 8 800 грн ИЛИ вод. права + 4 400 грн ИЛИ загр. паспорт (биом.) + 4 400 грн', $this->depositText($ru));
        $this->assertStringContainsString('<span class="sale-offers__price">8 800 грн</span>', $ru);
        $this->assertSame(0, substr_count($uk, 'Купівля') + substr_count($ru, 'Покупка'));
        $this->assertStringNotContainsString('class="rent-prices"', $uk, 'the daily rates live in the tariff table only');
        preg_match('~<section class="tariff">(.*?)</section>~s', $uk, $block);
        $this->assertSame(5, substr_count($block[1], '<tr>'), 'four stored days and the next-day rate: the one place for rates');
        // P-507: there is no price COLUMN any more - the price stands in its row of the one list, asserted above.
        $this->assertStringNotContainsString('<th>Ціна</th>', $uk);
    }

    public function test_tags_are_listed_in_the_pages_language(): void
    {
        $product = $this->product('tagged');
        $tag = CatalogueTag::create([]);
        $tag->translations()->create(['locale' => 'uk', 'name' => 'намети']);
        $tag->translations()->create(['locale' => 'ru', 'name' => 'палатки']);
        $product->tags()->attach($tag->id);

        // P-344: a tag is a link now (production prints plain text - a departure, see TagController), so the
        // words are read from the text of the paragraph; the links are asserted in TagPageTest.
        $text = fn (string $html) => preg_match('~<p class="tags">(.*?)</p>~s', $html, $m) ? strip_tags($m[1]) : '';
        $this->assertSame('Мітки: намети', $text($this->page($product)));
        $this->assertSame('Метки: палатки', $text($this->page($product, 'ru')));
        $this->assertStringNotContainsString('Мітки', $this->page($this->product('untagged')));
    }

    public function test_every_value_of_a_repeated_characteristic_is_shown_and_none_is_the_value(): void
    {
        $type = $this->type();
        $product = $this->product('many-values');
        $product->update(['catalogue_product_type_id' => $type->id]);
        $purpose = $this->attribute($type, 'Призначення', 'Предназначение');
        foreach (range(1, 13) as $n) {
            $this->give($product, $purpose, "значення {$n}", "значение {$n}");
        }

        $uk = $this->page($product);
        $ru = $this->page($product, 'ru');

        // P-459 (owner's return): counted in the «Характеристики» tab, which holds the whole list - the first
        // seven also stand in the short list above it, as they do on production's page.
        $this->assertCount(13, $this->values($this->specsTab($uk)), 'as many values as rows in the base, not "and 10 more"');
        $this->assertSame('значення 1', $this->values($this->specsTab($uk))[0]);
        $this->assertSame('значение 13', $this->values($this->specsTab($ru))[12], 'the same rows in the other language');
        $this->assertStringContainsString('Тип товару: Намети', $uk);
        $this->assertStringContainsString('Тип товара: Палатки', $ru);
        $this->assertStringContainsString('Призначення', $uk);
        $this->assertStringContainsString('Предназначение', $ru);
    }

    public function test_a_value_of_one_variant_is_marked_and_a_product_value_is_not(): void
    {
        $type = $this->type();
        $product = $this->product('variant-value');
        $product->update(['catalogue_product_type_id' => $type->id]);
        $variant = $this->variant($product, 'new', '10.00', 'ART-77', 'Червоний');
        $colour = $this->attribute($type, 'Колір', 'Цвет');
        $this->give($product, $colour, 'зелений', 'зелёный');
        $this->give($product, $colour, 'червоний', 'красный', variant: $variant);

        $values = $this->values($this->page($product));

        $this->assertSame('зелений', $values[0], 'the product value carries no mark');
        $this->assertSame('червоний (лише для варіанта: Новий, Червоний, арт. ART-77)', $values[1]);
        $this->assertSame('красный (только для варианта: Новый, Червоний (ru), арт. ART-77)', $this->values($this->page($product, 'ru'))[1]);
    }

    /**
     * P-646: the shape of product 32 - the product's own "хакі (зелений)" and a used variant carrying
     * exactly the same. The storefront prints it once; the mark "лише для варіанта" promises a
     * difference, and on a repeat there is none.
     */
    public function test_a_variant_value_that_the_product_already_has_is_not_printed_twice(): void
    {
        $type = $this->type();
        $product = $this->product('variant-repeats-own');
        $product->update(['catalogue_product_type_id' => $type->id]);
        $used = $this->variant($product, 'used', '3300.00', 'alfa-3', null, 1);
        $colour = $this->attribute($type, 'Колір', 'Цвет');
        $class = $this->attribute($type, 'Клас палатки', 'Класс палатки');
        $this->give($product, $colour, 'пісочний', 'песочный');
        $khaki = $this->give($product, $colour, 'хакі (зелений)', 'хаки (зелёный)');
        $this->giveAgain($product, $colour, $khaki, $used);
        $touring = $this->give($product, $class, 'Туристична', 'Туристическая');
        $this->giveAgain($product, $class, $touring, $used);

        $uk = $this->values($this->specsTab($this->page($product)));
        $ru = $this->values($this->specsTab($this->page($product, 'ru')));

        $this->assertSame(['пісочний', 'хакі (зелений)', 'Туристична'], $uk, 'the variant adds nothing, so it is not printed');
        $this->assertSame(['песочный', 'хаки (зелёный)', 'Туристическая'], $ru, 'the same in the other language');
        $this->assertStringNotContainsString('лише для варіанта', $this->page($product), 'no mark where there is no difference');
        $this->assertStringNotContainsString('только для варианта', $this->page($product, 'ru'));
    }

    /** P-646: the dedup is variant-against-own only - a value the product does not have stays, with its mark. */
    public function test_a_variant_value_the_product_does_not_have_stays_with_its_mark(): void
    {
        $type = $this->type();
        $product = $this->product('variant-differs');
        $product->update(['catalogue_product_type_id' => $type->id]);
        $used = $this->variant($product, 'used', '3300.00', 'alfa-3', null, 1);
        $colour = $this->attribute($type, 'Колір', 'Цвет');
        $this->give($product, $colour, 'пісочний', 'песочный');
        $this->give($product, $colour, 'хакі (зелений)', 'хаки (зелёный)', variant: $used);

        $values = $this->values($this->specsTab($this->page($product)));

        $this->assertSame('пісочний', $values[0]);
        $this->assertSame('хакі (зелений) (лише для варіанта: Б/в, арт. alfa-3)', $values[1], 'a different value is still the variant\'s own');
    }

    /** P-646: variant against variant is a different question, and nothing here decides it - both stay. */
    public function test_two_variants_carrying_the_same_value_both_stay(): void
    {
        $type = $this->type();
        $product = $this->product('two-variants-one-value');
        $product->update(['catalogue_product_type_id' => $type->id]);
        $first = $this->variant($product, 'new', '100.00', 'P-1', null, 1);
        $second = $this->variant($product, 'new', '200.00', 'P-2', null, 2);
        $colour = $this->attribute($type, 'Колір', 'Цвет');
        $green = $this->give($product, $colour, 'зелений', 'зелёный', variant: $first);
        $this->giveAgain($product, $colour, $green, $second);

        $values = $this->values($this->specsTab($this->page($product)));

        $this->assertCount(2, $values, 'the product has no own value here, so neither variant is a repeat');
        $this->assertSame('зелений (лише для варіанта: Новий, арт. P-1)', $values[0]);
        $this->assertSame('зелений (лише для варіанта: Новий, арт. P-2)', $values[1]);
    }

    public function test_a_composite_dimension_is_one_measurement_and_a_unit_is_not_printed_twice(): void
    {
        $type = $this->type();
        $product = $this->product('measures');
        $product->update(['catalogue_product_type_id' => $type->id]);
        $container = $this->attribute($type, 'Габарити', 'Габариты', ['value_type' => AttributeValueType::Dimension3dLength]);
        foreach ([2 => '29 cm', 0 => '50 cm', 1 => '34 cm'] as $index => $text) {
            $component = $this->attribute($type, "Габарити.{$index}", "Габариты.{$index}", [
                'value_type' => AttributeValueType::DimensionLength, 'unit' => 'm', 'parent_id' => $container->id, 'component_index' => $index,
            ], link: false);
            $this->give($product, $component, $text, $text, ['unit' => 'cm']);
        }
        $weight = $this->attribute($type, 'Вага', 'Вес', ['value_type' => AttributeValueType::DimensionWeight, 'unit' => 'kg']);
        $this->give($product, $weight, '3 kg', '3 kg', ['unit' => 'kg']);
        $volume = $this->attribute($type, 'Об’єм', 'Объём', ['value_type' => AttributeValueType::DimensionVolume, 'unit' => 'l']);
        $this->give($product, $volume, '40', '40');

        $html = $this->page($product);

        // P-459 (owner's return): read in the «Характеристики» tab, the one place that holds the whole list.
        $this->assertSame(['50 cm × 34 cm × 29 cm', '3 kg', '40 l'], $this->values($this->specsTab($html)));
        $this->assertStringNotContainsString('Габарити.0', $html, 'no fragment of the composite is a row of its own');
    }

    public function test_a_product_without_characteristics_or_a_type_prints_no_characteristics_block(): void
    {
        $bare = $this->product('bare');
        $typed = $this->product('typed-only');
        $typed->update(['catalogue_product_type_id' => $this->type()->id]);

        $this->assertStringNotContainsString('class="attributes"', $this->page($bare));
        $html = $this->page($typed);
        $this->assertStringNotContainsString('class="attributes"', $html);
        $this->assertStringContainsString('Тип товару: Намети', $html, 'the type is still said');
    }

    public function test_a_product_with_no_translation_in_the_asked_language_answers_in_the_other(): void
    {
        $product = CatalogueProduct::create(['slug' => 'half', 'is_rentable' => true, 'servicing_days' => 1, 'is_published' => true]);
        $product->translations()->create(['locale' => 'ru', 'name' => 'Только русское']);

        $this->assertMatchesRegularExpression('~<h1 data-product="\d+">Только русское</h1>~u', $this->page($product));
        $this->assertMatchesRegularExpression('~<h1 data-product="\d+">Только русское</h1>~u', $this->page($product, 'ru'));
    }

    /**
     * P-334: the product's own text was never printed. The description is html as stored (an inner h1 becomes an
     * h2: the page has one h1), the summary is plain text and escaped; each is in the asked language only.
     */
    public function test_the_description_and_the_summary_are_printed_in_the_pages_language_only(): void
    {
        $product = $this->product('texted');
        $product->translations()->where('locale', 'uk')->update(['summary' => 'Коротко <b>uk</b>', 'description' => '<h1>Заголовок</h1><p>Опис-uk <em>тут</em></p><table><tr><td>t</td></tr></table>']);
        $product->translations()->where('locale', 'ru')->update(['summary' => 'Кратко ru', 'description' => '<p>Описание-ru</p>']);

        $uk = $this->page($product);
        $this->assertStringContainsString('<div class="product-description"><h2>Заголовок</h2><p>Опис-uk <em>тут</em></p><table>', $uk, 'html stays html');
        $this->assertStringContainsString('<p class="product-summary">Коротко &lt;b&gt;uk&lt;/b&gt;</p>', $uk, 'the summary is text');
        $this->assertSame(1, substr_count($uk, '<h1'), 'the name is the only h1');
        $this->assertStringNotContainsString('Описание-ru', $uk);
        $this->assertStringNotContainsString('Кратко ru', $uk);

        $ru = $this->page($product, 'ru');
        $this->assertStringContainsString('<div class="product-description"><p>Описание-ru</p></div>', $ru);
        $this->assertStringContainsString('<p class="product-summary">Кратко ru</p>', $ru);
        $this->assertStringNotContainsString('Опис-uk', $ru);
    }

    public function test_a_missing_or_blank_text_leaves_empty_space_and_no_caption(): void
    {
        $product = $this->product('untexted');
        $product->translations()->where('locale', 'uk')->update(['summary' => "  \n ", 'description' => '']);

        foreach (['uk', 'ru'] as $locale) {
            $html = $this->page($product, $locale);
            $this->assertStringNotContainsString('product-description', $html);
            $this->assertStringNotContainsString('product-summary', $html);
        }
    }

    /** ADR 0009: unlike the name, the text is not borrowed from the other language. */
    public function test_a_text_only_in_the_other_language_is_not_borrowed(): void
    {
        $product = CatalogueProduct::create(['slug' => 'half-text', 'is_rentable' => true, 'servicing_days' => 1, 'is_published' => true]);
        $product->translations()->create(['locale' => 'ru', 'name' => 'Только русское', 'description' => '<p>Только-ru-текст</p>', 'summary' => 'Только-ru-кратко']);

        $uk = $this->page($product);
        $this->assertMatchesRegularExpression('~<h1 data-product="\d+">Только русское</h1>~u', $uk);
        $this->assertStringNotContainsString('Только-ru', $uk);
        $this->assertStringContainsString('Только-ru-текст', $this->page($product, 'ru'));
    }

    public function test_an_unpublished_product_is_not_found(): void
    {
        $this->get($this->at('/product/'.$this->product('secret', published: false)->slug.'/'))->assertNotFound();
    }

    /**
     * P-519 (the owner's decision of 27.10, which knowingly repeals the seven rows of P-459): the characteristics stand ONCE,
     * in the «Характеристики» tab, every row of them, and the «Усі характеристики (ще N)» road is gone with the block it served.
     */
    private function productWithRows(string $slug, int $count): CatalogueProduct
    {
        $type = $this->type();
        $product = $this->product($slug);
        foreach (range(1, $count) as $n) {
            $this->give($product, $this->attribute($type, "Ознака $n", "Признак $n"), "Значення $n", "Значение $n");
        }
        $product->update(['catalogue_product_type_id' => $type->id]);

        return $product;
    }

    public function test_a_characteristic_stands_in_the_markup_exactly_once(): void
    {
        $html = $this->page($this->productWithRows('stand-once', 19));

        foreach ([1, 7, 8, 19] as $n) {
            $this->assertSame(1, substr_count($html, "Ознака $n<"), "the name of characteristic $n");
            $this->assertSame(1, substr_count($html, "Значення $n<"), "the value of characteristic $n");
        }
        $this->assertSame(1, substr_count($html, '<table class="attribute-table">'));
        $this->assertStringNotContainsString('<section class="attributes">', $html);
    }

    public function test_the_tab_holds_every_row_of_a_product_with_nineteen_characteristics(): void
    {
        $html = $this->page($this->productWithRows('nineteen-rows', 19));

        $this->assertCount(19, $this->values($this->specsTab($html)));
        $this->assertCount(19, $this->values($html), 'and not a single one outside the tab');
        $this->assertSame(19, substr_count($this->specsTab($html), '<tr>'));
        $this->assertStringNotContainsString('<details', $html, 'nothing is opened or closed - all of it is shown');
        $this->assertStringContainsString('id="tab-overview" checked', $html, 'the overview stays the tab that is open by default');
    }

    public function test_there_is_no_all_characteristics_road_anywhere(): void
    {
        $many = $this->productWithRows('no-road', 10);

        foreach (['uk' => 'Усі характеристики', 'ru' => 'Все характеристики'] as $locale => $words) {
            $html = $this->page($many, $locale);
            $this->assertStringNotContainsString($words, $html);
            $this->assertStringNotContainsString('attributes-more', $html);
        }
        foreach (['uk', 'ru'] as $locale) {
            $lines = require base_path("lang/$locale/sites.php");
            $this->assertArrayNotHasKey('attributes_all', $lines['product'], "the translation line of the road, $locale");
        }
        $this->assertStringNotContainsString('attributes_all', file_get_contents(resource_path('views/sites/prokat/product.blade.php')));
    }

    public function test_a_product_without_characteristics_keeps_the_tab_with_its_explanation_and_no_section_above(): void
    {
        $html = $this->page($this->product('nothing-to-list'));

        $this->assertStringContainsString('Характеристик для цієї речі ми ще не записали', $this->specsTab($html));
        $this->assertStringNotContainsString('<table class="attribute-table">', $html);
        $this->assertSame(1, substr_count($html, '<section'), 'the tabs are the only section');
        $this->assertStringNotContainsString('class="attributes"', $html);
    }

    public function test_the_table_carries_its_own_class_and_the_look_is_tied_to_it_not_to_a_section(): void
    {
        $html = $this->page($this->productWithRows('own-class', 3));
        $this->assertStringContainsString('<table class="attribute-table">', $this->specsTab($html));

        $css = StorefrontLook::css();
        $this->assertStringContainsString('.attribute-table th[scope="row"]', $css);
        $this->assertMatchesRegularExpression('~\.attribute-table ul \{[^}]*list-style: none~', $css, 'no bullets');
        $this->assertDoesNotMatchRegularExpression('~\.attributes\b~', $css, 'no rule is left on the section that is gone');
        $this->assertStringNotContainsString('attributes-more', $css);
    }

    /**
     * P-623 turned this claim around, and the owner's design is why. The page now has TWO COLUMNS: the
     * photographs on one side, and on the other everything a visitor decides with - the price of a thing
     * that is sold, the table of every rate, the calculator with its deposit, and what can be bought. The
     * product's own prose stands UNDER both columns.
     *
     * P-459 put the short text right after the price table so that nothing stood between the title and the
     * price (P-450); the order inside the column keeps that promise - what it costs, then what YOUR dates
     * cost - and `ProductCardTest` measures in a real browser how high the first rate ends up.
     */
    /**
     * P-623 (the owner's review of 07.11): the order of the LEFT column - the photographs, then the
     * product's own words, then «Ціна прокату». The prose used to stand below both columns, where P-450
     * had put it to keep the rate on the first screen of a phone; he has looked at the page again and
     * asked for this instead. It cost that screen nothing - the tags left the top in the same move, and
     * the first rate is now read 19 px HIGHER than before (`ProductCardTest` holds the numbers).
     */
    public function test_the_words_of_the_product_stand_under_the_photographs_and_above_the_price_table(): void
    {
        $product = $this->product('order-summary');
        $product->translations()->where('locale', 'uk')->update(['summary' => 'Коротко-тут']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 1]);
        $tariff->tiers()->create(['day' => 1, 'price' => 100]);
        $this->variant($product, 'new', '5000');

        $html = $this->page($product);

        $this->assertLessThan(strpos($html, 'class="calculator'), strpos($html, 'class="tariff"'), 'the table of every rate stands above the calculator');
        $this->assertLessThan(strpos($html, 'class="tariff"'), strpos($html, 'Коротко-тут'), 'the words stand above the rate table');
        $this->assertLessThan(strpos($html, 'Коротко-тут'), strpos($html, '<ul class="gallery'), 'and under the photographs');
        // And they are IN the gallery's own cell, which is what puts them in that column rather than
        // merely earlier on the page.
        $this->assertSame(1, preg_match('~<div class="pd-media">.*?Коротко-тут.*?</div>\s*<~s', $html), 'the words are in the left column with the photographs');
    }
}
