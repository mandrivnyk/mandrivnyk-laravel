<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Concerns\ReadsJsonLd;
use Tests\TestCase;

/**
 * P-315: the structured data of a category page and of a product page, read the way a machine reads
 * it. The set of types on each kind of page is the snapshot's (docs/seo/...-2026-09-22.json); the
 * prices come from the tariff; nothing about the park is in it - that is the guard's job
 * (`AvailabilityStaysBehindTheBackendTest`), this file keeps the content right.
 */
class CatalogueJsonLdTest extends TestCase
{
    use CreatesStorefrontRecords;
    use ReadsJsonLd;
    use RefreshDatabase;

    /** The organisation block's eight types, which every page of the snapshot that has structured data carries. */
    private const ORGANISATION = ['City', 'ContactPoint', 'Country', 'LocalBusiness', 'OfferCatalog', 'Organization', 'PostalAddress', 'Store'];

    private function rental(CatalogueProduct $product, array $tiers, float $next = 0): void
    {
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => $next, 'tier_count' => 14]);
        foreach ($tiers as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    private function picture(CatalogueProduct $product): void
    {
        CatalogueImage::create([
            'catalogue_product_id' => $product->id, 'path' => "catalogue/{$product->id}/a.jpg", 'original_filename' => 'a.jpg',
            'ext' => 'jpg', 'width' => 900, 'height' => 600, 'sort' => 0,
        ]);
    }

    private function brand(CatalogueProduct $product, string $value): void
    {
        $attribute = CatalogueAttribute::query()->firstOrCreate(['code' => 'brand'], [
            'value_type' => AttributeValueType::Varchar, 'is_selectable' => true, 'is_multiple' => false, 'status' => AttributeStatus::Public, 'sort' => 1,
        ]);
        $option = CatalogueAttributeValueOption::create(['catalogue_attribute_id' => $attribute->id, 'value' => $value, 'sort' => 1]);
        CatalogueAttributeValue::create([
            'catalogue_product_id' => $product->id, 'catalogue_attribute_id' => $attribute->id,
            'catalogue_attribute_value_option_id' => $option->id, 'catalogue_product_variant_id' => null, 'sort' => 1,
        ]);
    }

    private function variant(CatalogueProduct $product, int $price): void
    {
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $price, 'is_available' => true, 'sort' => 0]);
    }

    /** @return list<array<string, mixed>> */
    private function blocks(string $path): array
    {
        return $this->jsonLdBlocks($this->get($this->at($path))->assertOk()->getContent());
    }

    /** @param list<string> $types */
    private function sorted(array $types): array
    {
        sort($types, SORT_STRING);

        return $types;
    }

    public function test_a_rented_product_carries_the_types_of_the_snapshots_rented_product(): void
    {
        $product = $this->product('rented');
        $this->rental($product, [1 => 120, 2 => 200, 3 => 270], 55);
        $this->picture($product);
        $this->brand($product, 'Tramp (Україна)');

        $blocks = $this->blocks('/product/rented/');

        $this->assertCount(3, $blocks, 'the organisation, the breadcrumbs, the product');
        foreach ($blocks as $block) {
            $this->assertSame('https://schema.org', $block['@context']);
            $this->assertArrayHasKey('@type', $block);
        }
        // The snapshot's 262 product pages: the organisation's eight types and these ten.
        $this->assertSame($this->sorted([
            'AggregateOffer', 'Brand', 'BreadcrumbList', 'ImageObject', 'ListItem', 'Product', 'PropertyValue',
            'QuantitativeValue', 'UnitPriceSpecification', 'WebPage', ...self::ORGANISATION,
        ]), $this->jsonLdTypes($blocks));
    }

    public function test_the_brand_and_the_picture_are_there_only_when_the_product_has_them(): void
    {
        $this->rental($this->product('bare'), [1 => 100]);

        // The snapshot's 32 product pages without a brand have `ImageObject`, the 8 sold ones too; a
        // product with no picture of ours has none to describe - nothing is invented for it.
        $types = $this->jsonLdTypes($this->blocks('/product/bare/'));
        $this->assertNotContains('Brand', $types);
        $this->assertNotContains('ImageObject', $types);
        $this->assertContains('AggregateOffer', $types);
    }

    public function test_the_brand_loses_the_closing_ukraine_and_keeps_any_other_country(): void
    {
        $this->brand($this->product('home-made'), 'Tramp (Україна)');
        $this->brand($this->product('imported'), 'Osprey (США)');

        $this->assertSame('Tramp', $this->jsonLdObjects($this->blocks('/product/home-made/'), 'Brand')[0]['name']);
        $this->assertSame('Osprey (США)', $this->jsonLdObjects($this->blocks('/product/imported/'), 'Brand')[0]['name']);
    }

    public function test_a_sold_product_has_an_offer_with_its_price_and_no_rental_types(): void
    {
        $product = $this->product('cylinder');
        $this->variant($product, 353);
        $this->picture($product);

        $blocks = $this->blocks('/product/cylinder/');
        $types = $this->jsonLdTypes($blocks);

        $this->assertContains('Offer', $types);
        $this->assertNotContains('AggregateOffer', $types);
        $this->assertNotContains('UnitPriceSpecification', $types);
        $this->assertSame('353', $this->jsonLdObjects($blocks, 'Offer')[0]['price']);
        $this->assertSame('UAH', $this->jsonLdObjects($blocks, 'Offer')[0]['priceCurrency']);
    }

    public function test_a_product_with_neither_a_tariff_nor_a_price_has_no_offer_at_all(): void
    {
        $this->product('nothing-to-offer');

        $types = $this->jsonLdTypes($this->blocks('/product/nothing-to-offer/'));

        $this->assertContains('Product', $types);
        foreach (['Offer', 'AggregateOffer', 'UnitPriceSpecification'] as $type) {
            $this->assertNotContains($type, $types);
        }
    }

    /**
     * The card's third check: the prices of the structured data are the prices of the tariff, on three
     * products that differ in what they have, and a change of the tariff changes them - they are not
     * read from the page's text.
     */
    public function test_the_prices_are_the_tariffs_on_three_products(): void
    {
        // Steps and a rate past the last step: the day 1 price is the highest, the cheapest average
        // day is the next-day rate (55), the weekend day is 200 / 2.
        $full = $this->product('full-tariff');
        $this->rental($full, [1 => 120, 2 => 200, 3 => 270], 55);
        // Only the first day: nothing to average, so low = high, and no weekend line.
        $single = $this->product('single-day');
        $this->rental($single, [1 => 80]);
        // Averages that are not whole: 1010 / 7 = 144.2857..., cheaper than 150 / 1 and 290 / 2.
        $fraction = $this->product('fractions');
        $this->rental($fraction, [1 => 150, 2 => 290, 7 => 1010]);

        $offer = fn (string $slug) => $this->jsonLdObjects($this->blocks('/product/'.$slug.'/'), 'AggregateOffer')[0];
        $lines = fn (array $offer) => array_map(fn (array $line) => [$line['price'], $line['name']], $offer['priceSpecification']);

        $one = $offer('full-tariff');
        $this->assertSame(['55', '120', '5', 'UAH'], [$one['lowPrice'], $one['highPrice'], $one['offerCount'], $one['priceCurrency']]);
        $this->assertSame([['120', '1 day'], ['100', 'Weekend (Fri–Mon): two paid rental days']], $lines($one));

        $two = $offer('single-day');
        $this->assertSame(['80', '80', '1'], [$two['lowPrice'], $two['highPrice'], $two['offerCount']]);
        $this->assertSame([['80', '1 day']], $lines($two));

        $three = $offer('fractions');
        $this->assertSame(['144.29', '150', '4'], [$three['lowPrice'], $three['highPrice'], $three['offerCount']]);
        $this->assertSame([['150', '1 day'], ['145', 'Weekend (Fri–Mon): two paid rental days']], $lines($three));

        // The price of a day is the tariff's, so a new tariff is a new price on the very next request.
        $full->tariff->tiers()->where('day', 1)->update(['price' => 999]);
        $this->assertSame('999', $offer('full-tariff')['highPrice']);
    }

    public function test_the_blocks_are_valid_json_that_cannot_close_the_script_element(): void
    {
        $this->product('hostile', uk: 'Намет </script><b>"x"</b>', ru: 'Палатка');

        $html = $this->get($this->at('/product/hostile/'))->assertOk()->getContent();

        $this->assertSame(3, substr_count($html, '<script type="application/ld+json">'));
        // Every script that is opened is closed once, and no name adds a closing tag of its own. Said as the two
        // counts rather than as the number 3: the frame carries scripts of its own since P-589, and a page is free
        // to carry more - what may never happen is a `</script>` that nobody opened.
        $this->assertSame(substr_count($html, '<script'), substr_count($html, '</script>'), 'a name cannot add a closing tag of its own');
        $this->assertSame('Намет </script><b>"x"</b>', $this->jsonLdObjects($this->jsonLdBlocks($html), 'Product')[0]['name']);
    }

    public function test_breadcrumbs_run_from_home_through_the_categories_to_the_page(): void
    {
        $top = $this->category('top', uk: 'Верх', ru: 'Верх ru');
        $middle = $this->category('middle', uk: 'Середина', ru: 'Середина ru');
        $middle->update(['parent_id' => $top->id]);
        $product = $this->product('crumbs', uk: 'Намет', ru: 'Палатка');
        $product->categories()->attach($middle->id);
        $product->update(['catalogue_category_id' => $middle->id]);

        $crumbs = fn (string $path) => array_map(
            fn (array $item) => [$item['position'], $item['name'], $item['item'] ?? null],
            $this->jsonLdObjects($this->blocks($path), 'BreadcrumbList')[0]['itemListElement'],
        );
        $root = 'http://'.config('sites.prokat.host');

        $this->assertSame([
            [1, 'Головна', $root.'/'], [2, 'Верх', $root.'/category/top/'], [3, 'Середина', $root.'/category/middle/'], [4, 'Намет', null],
        ], $crumbs('/product/crumbs/'));
        // A category page's trail holds its ancestors, not itself, and then its own name without an address.
        $this->assertSame([
            [1, 'Головна', $root.'/'], [2, 'Верх', $root.'/category/top/'], [3, 'Середина', null],
        ], $crumbs('/category/middle/'));
        $this->assertSame([[1, 'Главная', $root.'/ru/'], [2, 'Верх ru', $root.'/ru/category/top/'], [3, 'Середина ru', $root.'/ru/category/middle/'], [4, 'Палатка', null]], $crumbs('/ru/product/crumbs/'));
        $this->assertSame('ru-RU', $this->jsonLdObjects($this->blocks('/ru/product/crumbs/'), 'BreadcrumbList')[0]['inLanguage']);
    }

    public function test_a_category_lists_its_products_with_their_offers_up_to_twelve(): void
    {
        $category = $this->category('listed');
        foreach (range(1, 14) as $n) {
            $product = $this->product(sprintf('listed-%02d', $n));
            $category->products()->attach($product->id, ['sort' => $n]);
            $n === 3 ? $this->variant($product, 75) : $this->rental($product, [1 => 100 + $n, 2 => 180]);
        }

        $blocks = $this->blocks('/category/listed/');
        $list = $this->jsonLdObjects($blocks, 'ItemList')[0];

        $this->assertSame(12, $list['numberOfItems'], 'production caps the list at twelve');
        $this->assertSame(range(1, 12), array_column($list['itemListElement'], 'position'));
        $this->assertSame('listed-01', substr($list['itemListElement'][0]['item']['sku'], 0, 9));
        $this->assertSame('WebPage', $list['mainEntityOfPage']['@type']);
        $types = $this->jsonLdTypes($blocks);
        // The snapshot's two categories that hold a sold product list both kinds of offer.
        foreach (['AggregateOffer', 'Offer', 'UnitPriceSpecification', 'Product', 'ListItem', 'PropertyValue', 'QuantitativeValue', 'WebPage', 'ItemList', 'BreadcrumbList'] as $type) {
            $this->assertContains($type, $types);
        }
        $this->assertNotContains('Brand', $types, 'a list item carries no brand on production');
        $this->assertNotContains('ImageObject', $types, 'nor a picture object');
    }

    public function test_a_category_without_products_has_breadcrumbs_and_the_organisation_and_no_list(): void
    {
        $this->category('hollow');

        $types = $this->jsonLdTypes($this->blocks('/category/hollow/'));

        // The snapshot's two empty categories: no ItemList, no WebPage, no Product.
        $this->assertSame($this->sorted(['BreadcrumbList', 'ListItem', ...self::ORGANISATION]), $types);
    }

    public function test_a_later_page_of_a_category_names_itself_in_the_list(): void
    {
        $category = $this->category('paged');
        foreach (range(1, 31) as $n) {
            $product = $this->product(sprintf('paged-%02d', $n));
            $category->products()->attach($product->id, ['sort' => $n]);
            $this->rental($product, [1 => 100]);
        }

        $list = $this->jsonLdObjects($this->blocks('/category/paged/?page=2'), 'ItemList')[0];

        $this->assertSame('http://'.config('sites.prokat.host').'/category/paged/?page=2', $list['url']);
        $this->assertSame(1, $list['numberOfItems']);
    }
}
