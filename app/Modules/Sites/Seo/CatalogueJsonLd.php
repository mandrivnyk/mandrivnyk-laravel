<?php

namespace App\Modules\Sites\Seo;

use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Support\Facades\Storage;

/**
 * P-315: the structured data of a category page and of a product page, as arrays ready for
 * {@see JsonLd::encode()}.
 *
 * **What it is measured against.** Not the code of legacy's third-party plugin `schemajsonld`, which
 * is not copied, but the snapshot of production (docs/seo/prokat.mandrivnyk.kiev.ua-2026-09-22.json,
 * `json_ld_types`): the same set of types on the same kind of page, and the same numbers. The values
 * are ours, read from our tables - and the prices from our tariffs, never from a page's text.
 *
 * **The blocks of a page.** The organisation block ({@see OrganizationJsonLd}, eight types, the one
 * the landings print), a `BreadcrumbList`, and one block of the page's own: an `ItemList` of up to
 * twelve products on a category, a `Product` on a product page.
 *
 * **Offers.** A product with a tariff is a rental: an `AggregateOffer` (the lowest and the highest
 * price of a day) with a `UnitPriceSpecification` for the day and for the weekend day. A product
 * without a tariff (four gas cylinders) is sold: a plain `Offer` with its price, and none when it
 * has no price. The formula of `lowPrice`, `highPrice` and `offerCount` is the rule of the
 * production site, kept as it is (see the P-315 report on `offerCount`).
 *
 * **What is NOT in it (ADR 0010).** No availability in any spelling - no `availability`, no stock
 * level, no "how many", no dates, no `priceValidUntil` (production's is a rolling date that looks like
 * a promise about the future), nothing read from the park's units, stock, capacity or bookings. The
 * inputs of this class are the product's name, images, tags, characteristics, tariff and price -
 * the same ones its page prints. `eligibleQuantity` is the unit the price is quoted for ("per one"),
 * not a quantity in stock. `AvailabilityStaysBehindTheBackendTest` fetches the pages, reads these
 * blocks as JSON and keeps it that way.
 */
final class CatalogueJsonLd
{
    /** The rows the production site caps: products of a list, keywords, characteristics, pictures. */
    public const LIST_LIMIT = 12;

    private const KEYWORDS_LIMIT = 10;

    private const PROPERTIES_LIMIT = 20;

    private const IMAGES_LIMIT = 6;

    private const LANGUAGES = ['uk' => 'uk-UA', 'ru' => 'ru-RU'];

    /** @param  string  $root  scheme and host the page is served on, without a trailing slash */
    public function __construct(private readonly string $root, private readonly string $locale) {}

    /**
     * @param  list<array{name: string, url: string}>  $trail  the categories above the page, the root first; the url is a path
     * @param  list<array{product: CatalogueProduct, name: string, url: string, image: ?CatalogueImage}>  $items  the products of the page, in order
     * @return list<array<string, mixed>>
     */
    public function category(string $url, string $name, ?string $description, array $trail, array $items, string $homeName, string $homePath): array
    {
        $blocks = [OrganizationJsonLd::data($this->root), $this->breadcrumbs($url, $name, $trail, $homeName, $homePath)];

        $listed = [];
        foreach (array_slice($items, 0, self::LIST_LIMIT) as $position => $item) {
            $itemUrl = $this->root.$item['url'];
            $product = $this->listedProduct($item['product'], $item['name'], $itemUrl, $item['image'], $name);
            $listed[] = [
                '@type' => 'ListItem',
                '@id' => $url.'#item-'.($position + 1),
                'url' => $itemUrl,
                'position' => $position + 1,
                'item' => $product,
            ];
        }

        if ($listed !== []) {
            $blocks[] = array_filter([
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                '@id' => $url.'#itemlist',
                'breadcrumb' => ['@id' => $url.'#breadcrumb'],
                'mainEntityOfPage' => array_filter([
                    '@type' => 'WebPage',
                    '@id' => $url,
                    'url' => $url,
                    'name' => $name,
                    'inLanguage' => $this->language(),
                    'breadcrumb' => ['@id' => $url.'#breadcrumb'],
                    'mainEntity' => ['@id' => $url.'#itemlist'],
                ]),
                'name' => $name,
                'description' => $description,
                'url' => $url,
                'inLanguage' => $this->language(),
                'itemListOrder' => 'https://schema.org/ItemListOrderAscending',
                'numberOfItems' => count($listed),
                'itemListElement' => $listed,
            ], static fn ($value) => $value !== null);
        }

        return $blocks;
    }

    /**
     * @param  list<array{name: string, url: string}>  $trail  the categories above the page, the root first, the product's own category last
     * @param  list<array{name: string, value: string}>  $properties  characteristics: a name and its values in one line
     * @param  list<string>  $tags
     * @param  list<string>  $categories  names of the categories the product lies in
     * @return list<array<string, mixed>>
     */
    public function product(CatalogueProduct $product, string $url, string $name, ?string $description, array $trail, $images, array $properties, array $tags, array $categories, ?string $brand, string $homeName, string $homePath): array
    {
        $urls = [];
        foreach ($images as $image) {
            $urls[] = $this->imageUrl($image);
            if (count($urls) >= self::IMAGES_LIMIT) {
                break;
            }
        }

        $page = [
            '@type' => 'WebPage',
            '@id' => $url,
            'url' => $url,
            'name' => $name,
            'headline' => $name,
            'inLanguage' => $this->language(),
            'about' => ['@id' => $url.'#product'],
            'mainEntity' => ['@id' => $url.'#product'],
            'breadcrumb' => ['@id' => $url.'#breadcrumb'],
            'description' => $description,
        ];
        if ($urls !== []) {
            $page['primaryImageOfPage'] = [
                '@type' => 'ImageObject',
                '@id' => $url.'#primaryimage',
                'url' => $urls[0],
                'contentUrl' => $urls[0],
                'caption' => $name,
                'name' => $name,
                'representativeOfPage' => true,
                'encodesCreativeWork' => ['@id' => $url.'#product'],
            ];
            $page['image'] = ['@id' => $url.'#primaryimage'];
            $page['thumbnailUrl'] = $urls[0];
        }

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            '@id' => $url.'#product',
            'name' => $name,
            'url' => $url,
            'mainEntityOfPage' => array_filter($page, static fn ($value) => $value !== null),
        ];
        if ($urls !== []) {
            $schema['image'] = $urls;
        }
        if ($description !== null) {
            $schema['description'] = $description;
        }
        $sku = self::sku($product);
        $schema['sku'] = $sku;
        $schema['identifier'] = ['@type' => 'PropertyValue', 'propertyID' => 'sku', 'value' => $sku];

        $keywords = array_slice(array_values(array_unique(array_filter($tags, static fn (string $tag) => $tag !== ''))), 0, self::KEYWORDS_LIMIT);
        if ($keywords !== []) {
            $schema['keywords'] = $keywords;
        }
        if ($categories !== []) {
            $schema['category'] = array_values(array_unique($categories));
        }
        $schema['additionalProperty'] = [];
        foreach (array_slice($properties, 0, self::PROPERTIES_LIMIT) as $property) {
            $schema['additionalProperty'][] = ['@type' => 'PropertyValue', 'name' => $property['name'], 'value' => $property['value']];
        }
        if ($schema['additionalProperty'] === []) {
            unset($schema['additionalProperty']);
        }
        if ($brand !== null && $brand !== '') {
            $schema['brand'] = ['@type' => 'Brand', 'name' => $brand];
        }
        $offer = $this->offer($product, $url);
        if ($offer !== null) {
            $schema['offers'] = $offer;
        }

        return [
            OrganizationJsonLd::data($this->root),
            $this->breadcrumbs($url, $name, $trail, $homeName, $homePath),
            $schema,
        ];
    }

    /**
     * P-458: the links of the trail, home first and the page itself last (no address) - the ONE list that both the structured data above
     * and the visible trail on the page are made from, so the two cannot differ.
     *
     * @param  list<array{name: string, url: string}>  $trail
     * @return list<array{name: string, url: string|null}>
     */
    public static function crumbs(array $trail, string $current, string $homeName, string $homePath): array
    {
        $crumbs = [['name' => $homeName, 'url' => $homePath]];
        foreach ($trail as $crumb) {
            $crumbs[] = ['name' => $crumb['name'], 'url' => $crumb['url']];
        }
        $crumbs[] = ['name' => $current, 'url' => null];

        return $crumbs;
    }

    /**
     * The `BreadcrumbList`: home, the categories above, and the page itself - which, as on production,
     * is a name without an address (the page is the one being read).
     *
     * @param  list<array{name: string, url: string}>  $trail
     * @return array<string, mixed>
     */
    public function breadcrumbs(string $url, string $current, array $trail, string $homeName, string $homePath): array
    {
        $crumbs = [];
        foreach (self::crumbs($trail, $current, $homeName, $homePath) as $crumb) {
            $crumbs[] = $crumb['url'] === null ? ['name' => $crumb['name']] : ['name' => $crumb['name'], 'item' => $this->root.$crumb['url']];
        }

        $elements = [];
        foreach ($crumbs as $index => $crumb) {
            $elements[] = ['@type' => 'ListItem', 'position' => $index + 1] + $crumb;
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            '@id' => $url.'#breadcrumb',
            'inLanguage' => $this->language(),
            'itemListElement' => $elements,
        ];
    }

    /**
     * The offer of a product: an `AggregateOffer` for a rental, an `Offer` for a sale, `null` for a
     * product that has neither a tariff nor a price. Public for the test that compares it with the
     * tariff of the three products the card names.
     *
     * @return ?array<string, mixed>
     */
    public function offer(CatalogueProduct $product, string $url): ?array
    {
        if ($product->tariff !== null) {
            return $this->rentalOffer($product->tariff, $url);
        }

        $price = $product->price;
        if ($price === null) {
            return null;
        }

        return [
            '@type' => 'Offer',
            '@id' => $url.'#offer',
            'itemOffered' => ['@id' => $url.'#product'],
            'url' => $url,
            'seller' => ['@id' => $this->root.'/#organization'],
            'eligibleRegion' => 'UA',
            'eligibleQuantity' => ['@type' => 'QuantitativeValue', 'value' => 1, 'unitCode' => 'C62'],
            'priceCurrency' => 'UAH',
            'price' => (string) (int) round((float) $price),
        ];
    }

    /**
     * Prices of a day from the tariff: `highPrice` is the first day, `lowPrice` the cheapest of the
     * average day of every step (day N costs `price_N`, so `price_N / N`), of every day past the last
     * step, and of the weekend day (`price_2 / 2`, two paid days). A step that is not stored counts
     * as 0 and is passed over; a tariff with no first day has a `highPrice` of 0, as on production.
     *
     * @return array<string, mixed>
     */
    private function rentalOffer(RentalTariff $tariff, string $url): array
    {
        $prices = [];
        foreach ($tariff->tiers as $tier) {
            $prices[(int) $tier->day] = (float) $tier->price;
        }

        $high = $prices[1] ?? 0.0;
        $candidates = [];
        for ($day = 2; $day <= 14; $day++) {
            if (($prices[$day] ?? 0.0) > 0) {
                $candidates[] = $prices[$day] / $day;
            }
        }
        if ((float) $tariff->price_next > 0) {
            $candidates[] = (float) $tariff->price_next;
        }
        $weekend = $prices[2] ?? 0.0;
        if ($weekend > 0) {
            $candidates[] = $weekend / 2;
        }

        $low = self::price($candidates === [] ? $high : min($candidates));
        $high = self::price($high);
        $currency = (string) $tariff->currency;

        $specification = static fn (string $price, string $name): array => [
            '@type' => 'UnitPriceSpecification',
            'priceCurrency' => $currency,
            'price' => $price,
            'unitText' => 'day',
            'unitCode' => 'DAY',
            'referenceQuantity' => ['@type' => 'QuantitativeValue', 'value' => 1, 'unitCode' => 'DAY'],
            'name' => $name,
        ];
        $specifications = [$specification($high, '1 day')];
        if ($weekend > 0) {
            $specifications[] = $specification(self::price($weekend / 2), 'Weekend (Fri–Mon): two paid rental days');
        }

        return [
            '@type' => 'AggregateOffer',
            '@id' => $url.'#offer',
            'itemOffered' => ['@id' => $url.'#product'],
            'url' => $url,
            'seller' => ['@id' => $this->root.'/#organization'],
            'eligibleRegion' => 'UA',
            'eligibleQuantity' => ['@type' => 'QuantitativeValue', 'value' => 1, 'unitCode' => 'C62'],
            'businessFunction' => 'http://purl.org/goodrelations/v1#LeaseOut',
            'priceCurrency' => $currency,
            'lowPrice' => $low,
            'highPrice' => $high,
            'offerCount' => (string) (count($candidates) + 1),
            'category' => 'https://schema.org/Rental',
            'leaseLength' => ['@type' => 'QuantitativeValue', 'minValue' => 1, 'maxValue' => 14, 'unitCode' => 'DAY'],
            'priceSpecification' => $specifications,
        ];
    }

    /**
     * A product inside the `ItemList` of a category: no brand and no picture object (production's list
     * carries neither), but the identifier and the offer.
     *
     * @return array<string, mixed>
     */
    private function listedProduct(CatalogueProduct $product, string $name, string $url, ?CatalogueImage $image, string $category): array
    {
        $sku = self::sku($product);
        $item = [
            '@type' => 'Product',
            '@id' => $url.'#product',
            'name' => $name,
            'url' => $url,
            'mainEntityOfPage' => ['@id' => $url],
            'category' => $category,
            'sku' => $sku,
            'identifier' => ['@type' => 'PropertyValue', 'propertyID' => 'sku', 'value' => $sku],
        ];
        if ($image !== null) {
            $item['image'] = [$this->imageUrl($image)];
            $item['thumbnailUrl'] = $this->imageUrl($image);
        }
        $offer = $this->offer($product, $url);
        if ($offer !== null) {
            $item['offers'] = $offer;
        }

        return $item;
    }

    /** The stock-keeping code production prints: `product-<old id>`; a product made here has no old id and is named by its slug. */
    public static function sku(CatalogueProduct $product): string
    {
        return $product->legacy_id !== null ? 'product-'.$product->legacy_id : $product->slug;
    }

    private function imageUrl(CatalogueImage $image): string
    {
        $url = Storage::disk('public')->url($image->path);

        return preg_match('~^https?://~', $url) === 1 ? $url : $this->root.'/'.ltrim($url, '/');
    }

    private function language(): string
    {
        return self::LANGUAGES[$this->locale] ?? $this->locale;
    }

    /** Whole hryvnias stay whole, anything else keeps two decimals. */
    private static function price(float $value): string
    {
        $rounded = round($value, 2);

        return abs($rounded - round($rounded)) < 0.00001 ? (string) (int) round($rounded) : (string) $rounded;
    }
}
