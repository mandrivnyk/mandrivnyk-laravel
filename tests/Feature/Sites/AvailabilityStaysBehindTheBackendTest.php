<?php

namespace Tests\Feature\Sites;

use App\Modules\Content\Models\Blog;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\AttributeStatus;
use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueAttributeValue;
use App\Modules\Rental\Models\CatalogueAttributeValueOption;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCollection;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductRelation;
use App\Modules\Rental\Models\CatalogueProductType;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\CatalogueVariantStock;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesIntentLandingKits;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\Concerns\ReadsJsonLd;
use Tests\TestCase;

/**
 * P-304 / ADR 0010: availability of the park never crosses the public boundary - not in HTML, not
 * in JSON, not in JSON-LD, not in a sitemap, not in a feed. Written before any storefront page
 * with content exists, and meant to stay green from the first day.
 *
 * Two guards, because each catches what the other cannot:
 *
 * 1. Behaviour. A model is given a recognisable fleet - inventory numbers, a note, bookings on
 *    distinctive dates, a stock count, a capacity, an unavailable variant - and EVERY storefront
 *    address (found by walking the router, so a page added later is covered without anyone
 *    remembering to) is fetched in both languages, as HTML and as JSON. None of those values,
 *    and none of the usual structured-data words for stock, may appear in a body.
 * 2. Source. The storefront module, its views, routes and strings may not even reach for the
 *    availability and fleet classes or columns. This catches a leak that has no data in the
 *    fixture to show it, or one that hides in a branch the fixture does not take.
 */
class AvailabilityStaysBehindTheBackendTest extends TestCase
{
    use CreatesIntentLandingKits;
    use CreatesRealOrder;
    use CreatesStorefrontRecords;
    use ReadsJsonLd;
    use RefreshDatabase;

    private const INVENTORY_NO = 'ZZGUARD-INV-5521';

    private const NOTE = 'ZZGUARD-NOTE-5522';

    /** P-321: the inventory number of a unit of a landing's kit item (the sleeping bag a group asks ten of). */
    private const KIT_INVENTORY_NO = 'ZZGUARD-INV-5523';

    /** Values that exist only in the fleet fixture; none of them may be printed. */
    private const SECRETS = [
        self::INVENTORY_NO, self::NOTE, self::KIT_INVENTORY_NO,
        '2031-05-12', '2031-05-15', '12.05.2031', '15.05.2031', '12/05/2031', '2031-05-1',
    ];

    /** Numbers that are distinctive enough to look for as whole numbers. */
    private const SECRET_NUMBERS = ['7731', '4417'];

    /** The words structured data and feeds use for stock. */
    private const STOCK_WORDS = ['instock', 'outofstock', 'limitedavailability', 'soldout', 'itemavailability', 'blocked_dates', 'blockeddates', 'fleet_capacity'];

    protected function setUp(): void
    {
        parent::setUp();

        $depot = Location::create(['code' => 'guard', 'name' => 'Guard', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);

        $tracked = $this->product('guard-tracked');
        $tracked->update(['tracks_units' => true]);
        $unit = FleetUnit::create([
            'catalogue_product_id' => $tracked->id, 'inventory_no' => self::INVENTORY_NO,
            'condition_note' => self::NOTE, 'current_location_id' => $depot->id,
            'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
        $booking = RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $tracked->id,
            'quantity' => 7, 'date_from' => '2031-05-12', 'date_to' => '2031-05-15',
            'billed_days' => 3, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 3,
            'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $depot->id, 'return_location_id' => $depot->id,
        ]);
        Occupancy::create([
            'catalogue_product_id' => $tracked->id, 'fleet_unit_id' => $unit->id, 'location_id' => $depot->id,
            'cause' => OccupancyCause::Booking, 'booking_id' => $booking->id,
            'planned_from' => '2031-05-12', 'planned_to' => '2031-05-15',
        ]);
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $tracked->id, 'condition' => 'new', 'price' => 100, 'is_available' => false, 'sort' => 0,
        ]);
        CatalogueVariantStock::create(['catalogue_product_variant_id' => $variant->id, 'location_id' => $depot->id, 'quantity' => 7731]);
        // P-570: a new row is printed only where it can be bought, so the purchase list this test walks needs one that can.
        CatalogueProductVariant::create([
            'catalogue_product_id' => $tracked->id, 'condition' => 'new', 'price' => 120, 'is_available' => true, 'stock' => 3, 'sort' => 1,
        ]);

        $counted = $this->product('guard-counted');
        $counted->update(['fleet_capacity' => 4417]);

        // P-305: the category page lists both models, so the walk below looks at a page that has
        // the fleet's products on it - one with an unavailable variant, one with a capacity and an
        // available priced variant - and not at an empty frame. A subcategory is there too.
        CatalogueProductVariant::create([
            'catalogue_product_id' => $counted->id, 'condition' => 'used', 'price' => 250, 'is_available' => true, 'sort' => 0,
        ]);
        $category = $this->category('guard-category');
        $category->update(['includes_subcategory_products' => true]);
        $category->products()->attach([$tracked->id => ['sort' => 0], $counted->id => ['sort' => 1]]);
        $this->category('guard-subcategory')->update(['parent_id' => $category->id]);

        // P-326: the home page is the sixth kind of page with products on it (a product set) and the one that
        // also lists categories. The two fleet models are in the set `promo` (the one the theme shows), and
        // the guard category is a root that is also flagged for the home page, with its subcategory flagged
        // too - so the walk looks at a home page with a set, roots and popular categories on it, not at the
        // bare frame (the guard has been blind six times, each time on fixture data).
        $promo = CatalogueCollection::create(['legacy_id' => 'promo', 'slug' => 'promo', 'sort' => 2]);
        $promo->translations()->create(['locale' => 'ru', 'name' => 'guard-set']);
        $promo->entries()->create(['catalogue_product_id' => $tracked->id, 'sort' => 0, 'legacy_id' => 'promo:tracked']);
        $promo->entries()->create(['catalogue_product_id' => $counted->id, 'sort' => 1, 'legacy_id' => 'promo:counted']);
        $category->update(['show_on_homepage' => true]);
        CatalogueCategory::query()->where('slug', 'guard-subcategory')->update(['show_on_homepage' => true]);

        // P-306: the product page prints a gallery, variants, a tariff, tags and characteristics,
        // so the models that carry the fleet have all of them - a page with nothing on it would
        // pass this guard for the wrong reason (P-305: the guard was blind to the list card
        // because its fixture category was empty).
        $this->fillProductPage($tracked, $variant);
        $this->fillProductPage($counted, null);

        // P-344: a tag page is one more list of products. ONE tag carries both fleet models, so the walk meets
        // a tag page with cards on it (the tags above are one per model and share a name - the page of the
        // first would list one model only). The walk fills the route's `{tag}` with this name.
        $pageTag = CatalogueTag::create([]);
        foreach (['uk', 'ru'] as $locale) {
            $pageTag->translations()->create(['locale' => $locale, 'name' => 'guard-tag-page']);
        }
        $pageTag->products()->attach([$tracked->id, $counted->id]);

        // P-339: the product page also lists the products tied by hand. Each fleet model points at the other
        // (cross from the tracked one, up from the counted one), so both pages carry a block of cards with
        // the fleet's products in them - not an absent block.
        CatalogueProductRelation::create(['catalogue_product_id' => $tracked->id, 'related_product_id' => $counted->id, 'kind' => 'cross']);
        CatalogueProductRelation::create(['catalogue_product_id' => $counted->id, 'related_product_id' => $tracked->id, 'kind' => 'up']);

        // P-307: the category page also prints a price table. The two models are in it (their own
        // category is the guard category, and they have tariffs), and the minimum is lowered to
        // what the fixture has, so the walk looks at a table and not at its absence.
        $tracked->update(['catalogue_category_id' => $category->id]);
        $counted->update(['catalogue_category_id' => $category->id]);
        config(['sites.prokat.price_table.minimum_products' => 1]);

        // P-312: a static page is a new kind of response, reached by the router's `{slug}` route.
        // The walk fills that parameter with `guard-tracked`, so a page of that slug exists in both
        // languages - without it the walk would get a 404 there and see no page at all.
        $page = StaticPage::create(['is_published' => true, 'sort' => 0]);
        foreach (['uk', 'ru'] as $locale) {
            $page->translations()->create(['locale' => $locale, 'slug' => 'guard-tracked/', 'name' => 'guard-static-'.$locale, 'content' => '<p>guard-static-text</p><div class="faq-item"><div class="faq-question">guard-faq-question</div><div class="faq-answer">guard-faq-answer</div></div>']);
        }

        // P-320: a blog index and a blog post are the fifth and sixth kinds of page, reached by routes
        // of their own (`/news/`, `/news/{slug}`), one pair per blog. The walk fills the post's
        // parameter with `guard-post`, so a published post of that slug exists in each blog - without
        // it the walk would get a 404 there and see neither the index's list nor the post.
        // P-328: the two guard posts are each other's pair, so the walk meets the page that prints the
        // `hreflang` set read from `blog_post_params` and a language switch that leads to the other post.
        $pair = ['seo_hreflang_uk' => '/'.config('sites.blogs.uk.path').'/guard-post/', 'seo_hreflang_ru' => '/'.config('sites.blogs.ru.path').'/guard-post/'];
        foreach ((array) config('sites.blogs') as $locale => $config) {
            $blog = Blog::create(['locale' => $locale, 'slug' => $config['blog'], 'name' => 'guard-blog-'.$locale, 'status' => 'public', 'sort' => 0]);
            $post = $blog->posts()->create([
                'slug' => 'guard-post', 'title' => 'guard-blog-post-'.$locale, 'status' => 'published',
                'published_at' => '2024-02-18 14:35:29', 'body' => '<p>guard-blog-text</p>',
            ]);
            foreach ($pair as $name => $value) {
                $post->params()->create(['name' => $name, 'value' => $value]);
            }
        }

        // P-321: the intent landings are one more kind of page, and the one where the temptation is
        // strongest - a kit of ten sleeping bags begs the question "are there ten". The twelve products
        // of the kits exist (without them the landings would be 404-free but EMPTY, and the walk would
        // pass on a page with nothing on it - the guard has been blind four times on fixture data), and
        // three of them carry the fleet: a unit and a booking on the sleeping bag (476), a stock of 7731
        // on the mat (388), a capacity of 4417 on the four-person tent (490).
        $kitProducts = $this->kitProducts();
        $bag = $kitProducts[476];
        $bag->update(['tracks_units' => true]);
        $bagUnit = FleetUnit::create([
            'catalogue_product_id' => $bag->id, 'inventory_no' => self::KIT_INVENTORY_NO,
            'condition_note' => self::NOTE, 'current_location_id' => $depot->id,
            'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
        $bagBooking = RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $bag->id,
            'quantity' => 10, 'date_from' => '2031-05-12', 'date_to' => '2031-05-15',
            'billed_days' => 3, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 3,
            'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $depot->id, 'return_location_id' => $depot->id,
        ]);
        Occupancy::create([
            'catalogue_product_id' => $bag->id, 'fleet_unit_id' => $bagUnit->id, 'location_id' => $depot->id,
            'cause' => OccupancyCause::Booking, 'booking_id' => $bagBooking->id,
            'planned_from' => '2031-05-12', 'planned_to' => '2031-05-15',
        ]);
        CatalogueVariantStock::create(['catalogue_product_variant_id' => $kitProducts[388]->variants()->first()->id, 'location_id' => $depot->id, 'quantity' => 7731]);
        $kitProducts[490]->update(['fleet_capacity' => 4417]);
    }

    private function fillProductPage(CatalogueProduct $product, ?CatalogueProductVariant $variant): void
    {
        CatalogueImage::create([
            'catalogue_product_id' => $product->id, 'path' => "catalogue/{$product->id}/guard.jpg", 'original_filename' => 'guard.jpg',
            'ext' => 'jpg', 'width' => 900, 'height' => 600, 'sort' => 0,
        ]);
        // P-334: the product's own text is stored html and may say anything; the guard must walk a page that prints it.
        foreach (['uk', 'ru'] as $locale) {
            $product->translations()->where('locale', $locale)->update([
                'summary' => 'guard-summary-'.$locale,
                'description' => '<p>guard-description-'.$locale.'</p>',
            ]);
        }
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        foreach ([1 => 120, 2 => 200, 3 => 270] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
        $tag = CatalogueTag::create([]);
        $tag->translations()->create(['locale' => 'uk', 'name' => 'guard-тег']);
        $tag->translations()->create(['locale' => 'ru', 'name' => 'guard-тег']);
        $product->tags()->attach($tag->id);

        $type = CatalogueProductType::create(['code' => 'guard-type-'.$product->id, 'sort' => 1]);
        $type->translations()->create(['locale' => 'uk', 'name' => 'guard-тип']);
        $product->update(['catalogue_product_type_id' => $type->id]);
        $attribute = CatalogueAttribute::create([
            'code' => 'guard-attr-'.$product->id, 'value_type' => AttributeValueType::Varchar, 'is_selectable' => true,
            'is_multiple' => true, 'status' => AttributeStatus::Public, 'sort' => 1,
        ]);
        $attribute->translations()->create(['locale' => 'uk', 'name' => 'guard-характеристика']);
        $type->attributes()->attach($attribute->id, ['sort' => 1]);
        foreach (array_filter([null, $variant?->id], fn ($id, $i) => $i === 0 || $id !== null, ARRAY_FILTER_USE_BOTH) as $variantId) {
            $option = CatalogueAttributeValueOption::create(['catalogue_attribute_id' => $attribute->id, 'value' => 'guard-значення'.($variantId === null ? '' : '-варіанта'), 'sort' => 1]);
            CatalogueAttributeValue::create([
                'catalogue_product_id' => $product->id, 'catalogue_attribute_id' => $attribute->id,
                'catalogue_attribute_value_option_id' => $option->id, 'catalogue_product_variant_id' => $variantId, 'sort' => 1,
            ]);
        }
    }

    /**
     * P-306 / ADR 0010: the product page is where the temptation is natural - how many are free,
     * when the nearest date is. The fixture's two models carry the fleet (units with an inventory
     * number and a note, a booking on distinctive dates, a stock of 7731, a capacity of 4417, a
     * variant marked unavailable) AND a full page (gallery, variants, tariff, tags, type and
     * characteristics, a characteristic of one variant). The page must show all of the latter -
     * otherwise this passes on an empty frame - and none of the former, in the body or in any
     * header, in either language, as HTML and as JSON.
     */
    public function test_the_product_page_prints_its_content_and_nothing_of_the_fleet(): void
    {
        foreach (['guard-tracked', 'guard-counted'] as $slug) {
            foreach (['/product/'.$slug.'/', '/ru/product/'.$slug.'/'] as $path) {
                foreach ([[], ['Accept' => 'application/json']] as $headers) {
                    $response = $this->withHeaders($headers)->get($this->at($path))->assertOk();
                    $body = $response->getContent();

                    $this->assertStringContainsString('<picture', $body, "{$path} has its gallery");
                    $this->assertStringContainsString('guard-тег', $body);
                    if ($headers === []) {
                        $locale = str_starts_with($path, '/ru/') ? 'ru' : 'uk';
                        $this->assertStringContainsString('<div class="product-description"><p>guard-description-'.$locale.'</p></div>', $body, "{$path} prints its description");
                        $this->assertStringContainsString('guard-summary-'.$locale, $body, "{$path} prints its summary");
                    }
                    $this->assertStringContainsString('guard-значення', $body);
                    $this->assertStringContainsString('270', $body, 'the tariff table is there');
                    // P-507: the table of variants is gone - the ONE purchase list replaced it, under the calculator.
                    $this->assertStringContainsString('class="sale-offers"', $body);
                    $this->assertStringContainsString('seo-product-guide', $body, "{$path} has its guide link");
                    $this->assertStringContainsString($slug === 'guard-tracked' ? 'related-cross' : 'related-up', $body, "{$path} has its related products");

                    $everything = $body."\n".$response->headers;
                    foreach ([...self::SECRETS, ...self::SECRET_NUMBERS] as $secret) {
                        $this->assertStringNotContainsString($secret, $everything, "{$path} prints {$secret}");
                    }
                    foreach (self::STOCK_WORDS as $word) {
                        $this->assertStringNotContainsString($word, strtolower($everything), "{$path} prints {$word}");
                    }
                }
            }
        }

        // P-570: a variant marked unavailable is no row of the purchase list any more (a new row stands only where it can be
        // bought), so its price is not printed; the one that can be bought is listed with its price, and nothing is flagged.
        $tracked = $this->get($this->at('/product/guard-tracked/'))->getContent();
        $this->assertStringNotContainsString('100 грн', $tracked, 'the unavailable variant is not a row');
        $this->assertStringContainsString('120 грн', $tracked, 'the buyable one is listed with its price');
        $this->assertStringNotContainsString('class="price"', $tracked);
        $this->assertStringContainsString('250 грн', $this->get($this->at('/product/guard-counted/'))->getContent());
    }

    /**
     * P-360: the static page and the blog post print structured data of their own now - the shop's block, a `FAQPage` made
     * from the page's questions, a `BlogPosting`. The walk above fetches both pages in both languages, so the secrets are
     * looked for in these blocks too; this test makes sure the blocks are THERE, so the walk is not looking at a page
     * without them (the guard has been blind six times, each time on fixture data).
     */
    public function test_the_blocks_of_the_static_page_and_the_post_are_on_the_pages_the_guard_walks(): void
    {
        foreach (['uk' => ['/guard-tracked/', '/'.config('sites.blogs.uk.path').'/guard-post/'], 'ru' => ['/ru/guard-tracked/', '/'.config('sites.blogs.ru.path').'/guard-post/']] as $locale => [$static, $post]) {
            $staticBlocks = $this->jsonLdBlocks($this->get($this->at($static))->assertOk()->getContent());
            $this->assertContains('FAQPage', $this->jsonLdTypes($staticBlocks), "{$static} has its FAQ block");
            $this->assertContains('LocalBusiness', $this->jsonLdTypes($staticBlocks), "{$static} has the shop's block");
            $this->assertStringContainsString('guard-faq-answer', json_encode($staticBlocks, JSON_UNESCAPED_UNICODE));

            $postBlocks = $this->jsonLdBlocks($this->get($this->at($post))->assertOk()->getContent());
            $this->assertSame(['BlogPosting', 'Organization', 'WebPage'], $this->jsonLdTypes($postBlocks), "{$post} has its BlogPosting");
            $this->assertSame('guard-blog-post-'.$locale, $postBlocks[0]['headline']);
        }
    }

    /**
     * P-314: the title and the description are a new kind of output on the same pages, and a price
     * sits right in the description. The guard's own fixture must reach them - otherwise the walk
     * above would pass on pages whose meta tags it never saw (the guard has been blind four times
     * on fixture data, not on its logic). The fixture tariff's two-day price is 200.
     */
    public function test_the_guard_sees_the_description_and_the_title_of_the_product_and_category_pages(): void
    {
        foreach (['/product/guard-tracked/', '/product/guard-counted/'] as $path) {
            $body = $this->get($this->at($path))->assertOk()->getContent();

            $this->assertMatchesRegularExpression('~<meta name="description" content="[^"]*за 200 грн\.[^"]*">~u', $body, "{$path} prints the price in its description");
            $this->assertStringContainsString(' у Києві | Mandrivnyk</title>', $body);
        }

        $category = $this->get($this->at('/category/guard-category/'))->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="description" content="Категорія guard-category в оренду у Києві.', $category);
    }

    /**
     * P-305: the category page is a page with content, and it is the first one that reads
     * products, prices and variants. It must list the fixture's products - otherwise the walk
     * above would be passing on an empty page - and still print none of the fleet.
     */
    public function test_the_category_page_lists_the_fleet_models_and_prints_nothing_of_the_fleet(): void
    {
        foreach (['/category/guard-category/', '/ru/category/guard-category/'] as $path) {
            $body = $this->get($this->at($path))->assertOk()->getContent();

            $this->assertStringContainsString('/product/guard-tracked/', $body);
            $this->assertStringContainsString('/product/guard-counted/', $body);
            $this->assertStringContainsString('250', $body, 'the price from the variants is on the page');
            $this->assertStringContainsString('/category/guard-subcategory/', $body);

            foreach ([...self::SECRETS, ...self::SECRET_NUMBERS] as $secret) {
                $this->assertStringNotContainsString($secret, $body, "{$path} prints {$secret}");
            }
            foreach (self::STOCK_WORDS as $word) {
                $this->assertStringNotContainsString($word, strtolower($body), "{$path} prints {$word}");
            }
        }
    }

    /**
     * P-307 / ADR 0010: the price table sits under the list of a category and names every model by
     * its tariff. It must hold the fleet models' prices - otherwise this passes on a page without
     * the table - and none of the fleet, in the body or the headers, in either language.
     */
    public function test_the_price_table_prints_the_prices_of_the_fleet_models_and_nothing_of_the_fleet(): void
    {
        foreach (['/category/guard-category/', '/ru/category/guard-category/'] as $path) {
            $response = $this->get($this->at($path))->assertOk();
            $body = $response->getContent();

            $this->assertStringContainsString('<section class="rental-price-table">', $body, "{$path} has its table");
            preg_match('~<section class="rental-price-table">.*?</section>~s', $body, $table);
            $this->assertSame(2, substr_count($table[0], '<th scope="row">'), 'both fleet models are in the table');
            $this->assertStringContainsString('<td>270 грн</td>', $table[0]);

            $everything = $body."\n".$response->headers;
            foreach ([...self::SECRETS, ...self::SECRET_NUMBERS] as $secret) {
                $this->assertStringNotContainsString($secret, $everything, "{$path} prints {$secret}");
            }
            foreach (self::STOCK_WORDS as $word) {
                $this->assertStringNotContainsString($word, strtolower($everything), "{$path} prints {$word}");
            }
        }
    }

    /**
     * P-312: a static page is the fourth kind of page. It must print its stored text - otherwise the
     * walk passes on a 404 - and none of the fleet, in the body or the headers, in both languages,
     * as HTML and as JSON.
     */
    public function test_the_static_page_prints_its_text_and_nothing_of_the_fleet(): void
    {
        foreach (['/guard-tracked/', '/ru/guard-tracked/'] as $path) {
            foreach ([[], ['Accept' => 'application/json']] as $headers) {
                $response = $this->withHeaders($headers)->get($this->at($path))->assertOk();
                $everything = $response->getContent()."\n".$response->headers;

                $this->assertStringContainsString('guard-static-text', $everything, "{$path} prints its page");
                foreach ([...self::SECRETS, ...self::SECRET_NUMBERS] as $secret) {
                    $this->assertStringNotContainsString($secret, $everything, "{$path} prints {$secret}");
                }
                foreach (self::STOCK_WORDS as $word) {
                    $this->assertStringNotContainsString($word, strtolower($everything), "{$path} prints {$word}");
                }
            }
        }
    }

    /**
     * P-320: the blog index lists the posts and the post prints its text; neither may print anything
     * of the fleet. The text must be there - otherwise this passes on a 404 or an empty list - in
     * the body and the headers, in both blogs, as HTML and as JSON.
     */
    public function test_the_blog_index_and_the_blog_post_print_their_text_and_nothing_of_the_fleet(): void
    {
        foreach (['/turistichniy-prokat-mandrivnyk/' => 'uk', '/news/' => 'ru'] as $index => $locale) {
            foreach ([[$index, 'guard-blog-post-'.$locale], [$index.'guard-post/', 'guard-blog-text']] as [$path, $printed]) {
                foreach ([[], ['Accept' => 'application/json']] as $headers) {
                    $response = $this->withHeaders($headers)->get($this->at($path))->assertOk();
                    $everything = $response->getContent()."\n".$response->headers;

                    $this->assertStringContainsString($printed, $everything, "{$path} prints its content");
                    foreach ([...self::SECRETS, ...self::SECRET_NUMBERS] as $secret) {
                        $this->assertStringNotContainsString($secret, $everything, "{$path} prints {$secret}");
                    }
                    foreach (self::STOCK_WORDS as $word) {
                        $this->assertStringNotContainsString($word, strtolower($everything), "{$path} prints {$word}");
                    }
                }
            }
        }
    }

    /**
     * P-321 / ADR 0010: an intent landing is a page of kits, and "ten sleeping bags" begs the question
     * whether there are ten. It must print the kits, with their prices (a kit short of an item prints
     * an alert instead of a total, so no alert means every item was found and priced), and none of the
     * fleet - the unit, the booking and its dates, the stock, the capacity - in the body or the headers,
     * in both languages, as HTML and as JSON. Without the products in the fixture the page would be
     * "clean" for the wrong reason.
     */
    public function test_the_intent_landings_print_their_kits_and_nothing_of_the_fleet(): void
    {
        $seen = 0;
        $bodies = [];
        foreach ((array) config('sites.landings.pages') as $kind => $page) {
            foreach ($page['slug'] as $locale => $slug) {
                $path = StorefrontUrl::path($locale, $slug);
                foreach ([[], ['Accept' => 'application/json']] as $headers) {
                    $response = $this->withHeaders($headers)->get($this->at($path))->assertOk();
                    $body = $response->getContent();
                    $everything = $body."\n".$response->headers;

                    $this->assertStringNotContainsString('role="alert"', $body, "{$path} is short of a kit item: the fixture does not reach the real page");
                    $this->assertStringContainsString($kind === 'terms' ? '<td>' : '<strong>', $body, "{$path} prints prices");
                    $this->assertStringContainsString(($locale === 'uk' ? 'Кіт' : 'Кит').' 476', $body, "{$path} lists the sleeping bag");
                    foreach ([...self::SECRETS, ...self::SECRET_NUMBERS] as $secret) {
                        $this->assertStringNotContainsString($secret, $everything, "{$path} prints {$secret}");
                    }
                    foreach (self::STOCK_WORDS as $word) {
                        $this->assertStringNotContainsString($word, strtolower($everything), "{$path} prints {$word}");
                    }
                    $bodies[] = [$path, $headers, $body];
                    $seen++;
                }
            }
        }
        $this->assertSame(12, $seen, 'three landings, two languages, HTML and JSON');

        // A leak need not be a number the fixture knows (a SUM over every stock row is 15462, not 7731),
        // so the secrets above are not the whole proof: take the fleet away - the bookings, the units,
        // the stock, the capacity - and the same pages must come back byte for byte.
        Occupancy::query()->delete();
        RentalBooking::query()->delete();
        FleetUnit::query()->delete();
        CatalogueVariantStock::query()->delete();
        CatalogueProduct::query()->update(['tracks_units' => false, 'fleet_capacity' => null]);
        foreach ($bodies as [$path, $headers, $before]) {
            $this->assertSame($before, $this->withHeaders($headers)->get($this->at($path))->getContent(), "{$path} changed when the fleet was taken away");
        }
    }

    /**
     * P-315 / ADR 0010: the structured data of the category and the product pages is read by machines, so
     * a leak there is the worst kind - nobody sees it. The pages are fetched in both languages, every
     * `ld+json` block is read AS JSON, and three things are required of it:
     *
     * 1. the blocks exist and hold the types the card promises (Product, AggregateOffer, UnitPriceSpecification,
     *    ItemList, ...) - a guard that looks at a page with no structured data passes for the wrong reason;
     * 2. no key of any block is a word of availability, stock, capacity, booking or reservation. The two
     *    that are not (`availableLanguage` of the contact point, a language; the quantities an offer is
     *    quoted for) are named, not skipped by a wildcard;
     * 3. take the fleet away - bookings, units, stock, capacity - and the same pages come back byte
     *    for byte. The numbers above find a value the fixture knows (7731, 4417); a SUM over every stock
     *    row is 15462 and a SUM over every capacity is 8834, which no fixture number names, and a leak
     *    made of one passes 1 and 2 untouched. Only this one sees it (the same fifth blindness P-321 found).
     */
    public function test_the_structured_data_of_the_catalogue_pages_holds_nothing_of_the_fleet(): void
    {
        $paths = [];
        foreach (['', '/ru'] as $prefix) {
            foreach (['/product/guard-tracked/', '/product/guard-counted/', '/category/guard-category/'] as $path) {
                $paths[] = $prefix.$path;
            }
        }

        $allowed = ['availableLanguage', 'eligibleQuantity', 'referenceQuantity'];
        $forbidden = '~avail|stock|inventor|capacity|booked|blocked|reserv|quantity~i';
        $before = [];
        foreach ($paths as $path) {
            $html = $this->get($this->at($path))->assertOk()->getContent();
            $blocks = $this->jsonLdBlocks($html);
            $types = $this->jsonLdTypes($blocks);

            $this->assertGreaterThanOrEqual(3, count($blocks), "{$path} has its structured data");
            foreach (['AggregateOffer', 'UnitPriceSpecification', 'Product', 'BreadcrumbList'] as $type) {
                $this->assertContains($type, $types, "{$path} carries {$type}: the fixture reaches the real blocks");
            }
            if (str_contains($path, '/category/')) {
                $this->assertContains('ItemList', $types);
                $this->assertContains('AggregateOffer', $types);
                $this->assertCount(2, $this->jsonLdObjects($blocks, 'AggregateOffer'), 'both fleet models are offered in the list');
            }

            foreach ($this->jsonLdKeys($blocks) as $key) {
                if (! in_array($key, $allowed, true)) {
                    $this->assertDoesNotMatchRegularExpression($forbidden, $key, "{$path} has the key {$key} in its structured data");
                }
            }
            $before[$path] = $html;
        }

        Occupancy::query()->delete();
        RentalBooking::query()->delete();
        FleetUnit::query()->delete();
        CatalogueVariantStock::query()->delete();
        CatalogueProduct::query()->update(['tracks_units' => false, 'fleet_capacity' => null]);

        foreach ($before as $path => $html) {
            $this->assertSame($html, $this->get($this->at($path))->getContent(), "{$path} changed when the fleet was taken away");
        }
    }

    /**
     * P-326 / ADR 0010: the home page lists a set of products - the two fleet models - and categories. It
     * must really print them (a card per model, with the price of its tariff, the guard category among the
     * roots and the popular ones), in both languages, as HTML and as JSON; none of the fleet may be in the
     * body, the headers or the structured data (every key of which is checked as a key, not as text); and
     * take the fleet away - bookings, units, stock, capacity - and both pages come back byte for byte.
     */
    public function test_the_home_page_prints_its_set_and_categories_and_nothing_of_the_fleet(): void
    {
        $bodies = [];
        foreach (['/', '/ru/'] as $path) {
            foreach ([[], ['Accept' => 'application/json']] as $headers) {
                $response = $this->withHeaders($headers)->get($this->at($path))->assertOk();
                $body = $response->getContent();
                $everything = $body."\n".$response->headers;

                // P-619: the set has no `data-collection` of its own in the owner's design - it is the row of
                // products, and what matters here is that the real page was reached and printed its things.
                $this->assertStringContainsString('class="products"', $body, "{$path} prints the set: the fixture reaches the real page");
                $this->assertStringContainsString('/product/guard-tracked/', $body);
                $this->assertStringContainsString('/product/guard-counted/', $body);
                $this->assertStringContainsString('250', $body, 'the price from the variants is on the page');
                $this->assertStringContainsString('/category/guard-category/', $body);
                $this->assertStringContainsString('/category/guard-subcategory/', $body);
                foreach ([...self::SECRETS, ...self::SECRET_NUMBERS] as $secret) {
                    $this->assertStringNotContainsString($secret, $everything, "{$path} prints {$secret}");
                }
                foreach (self::STOCK_WORDS as $word) {
                    $this->assertStringNotContainsString($word, strtolower($everything), "{$path} prints {$word}");
                }
                $bodies[] = [$path, $headers, $body];
            }

            $blocks = $this->jsonLdBlocks($this->get($this->at($path))->getContent());
            $this->assertContains('Organization', $this->jsonLdTypes($blocks), "{$path} has structured data");
            foreach ($this->jsonLdKeys($blocks) as $key) {
                if (! in_array($key, ['availableLanguage'], true)) {
                    $this->assertDoesNotMatchRegularExpression('~avail|stock|inventor|capacity|booked|blocked|reserv|quantity~i', $key, "{$path} has the key {$key} in its structured data");
                }
            }
        }

        Occupancy::query()->delete();
        RentalBooking::query()->delete();
        FleetUnit::query()->delete();
        CatalogueVariantStock::query()->delete();
        CatalogueProduct::query()->update(['tracks_units' => false, 'fleet_capacity' => null]);
        foreach ($bodies as [$path, $headers, $before]) {
            $this->assertSame($before, $this->withHeaders($headers)->get($this->at($path))->getContent(), "{$path} changed when the fleet was taken away");
        }
    }

    /**
     * P-340 / ADR 0010: the calculator is the first address that answers a question instead of
     * serving a page, and a JSON answer is a new kind of response - the walk below, which only
     * fetches GET addresses, would never reach it (the guard was blind to a new kind six times).
     * So it is asked here, on purpose, for both fleet models in both languages.
     *
     * The answer must be a REAL one (200 and a priced body - not a 404 the secrets cannot be in),
     * carry exactly the five fields, print none of the fleet or the stock words, in the body or in
     * a header, and - the stronger claim - be the same for the dates the fleet is booked on as for
     * dates of the same length that nothing touches, and the same whatever quantity is asked, up to
     * and past the fleet's own numbers: a calculator that knew the park would answer differently.
     */
    public function test_the_calculator_answers_the_same_for_booked_and_free_dates_and_prints_nothing_of_the_fleet(): void
    {
        $answered = 0;

        foreach (['guard-tracked', 'guard-counted'] as $slug) {
            foreach (['', '/ru'] as $prefix) {
                $url = $this->at($prefix.'/product/'.$slug.'/calculate/');

                // P-454: the booking moved from 2031-07-12..15 (a Saturday to a Tuesday, which the shop now moves to the Monday) to 2031-05-12..15, a Monday to a
                // Thursday, so that it is still the same day numbers as the free dates and the pages still read alike. 2031-05-12..15 is the fixture's booking; 2031-08-12..15 is free. Both are three days.
                $booked = $this->postJson($url, ['from' => '2031-05-12', 'to' => '2031-05-15', 'quantity' => 3]);
                $free = $this->postJson($url, ['from' => '2031-08-12', 'to' => '2031-08-15', 'quantity' => 3]);

                foreach ([$booked, $free] as $response) {
                    $response->assertOk();
                    $this->assertNotSame('', $response->getContent(), 'an empty body would pass for clean');
                    // P-389: `offer` is the sixth key, and it is NAMED here rather than tolerated:
                    // this fixture's rental does pass 70 % of its used price, so the set is the
                    // six. A seventh key, or a word about the park, still has to be declared.
                    $keys = collect($response->json())->keys()->sort()->values()->all();
                    $this->assertTrue(
                        in_array($keys, [
                            ['days', 'days_text', 'deposit', 'deposit_part', 'deposit_text', 'total', 'unit_price', 'weekend'],
                            ['days', 'days_text', 'deposit', 'deposit_part', 'deposit_text', 'offer', 'total', 'unit_price', 'weekend'],
                        ], true),
                        $url.': the five declared fields, plus `offer` and nothing else; got: '.implode(', ', $keys)
                    );
                    $this->assertSame(810, $response->json('total'), "{$slug}: the real price of 3 days x 3, not a stub");
                    $everything = $response->getContent()."\n".$response->headers;
                    foreach ([...self::SECRETS, ...self::SECRET_NUMBERS] as $secret) {
                        $this->assertStringNotContainsString($secret, $everything, "{$url} prints {$secret}");
                    }
                    foreach (self::STOCK_WORDS as $word) {
                        $this->assertStringNotContainsString($word, strtolower($everything), "{$url} prints {$word}");
                    }
                    $answered++;
                }
                $this->assertSame($free->getContent(), $booked->getContent(), "{$url} answers differently for booked dates");

                // The fleet's own numbers as quantities: asked for more than exists, the answer is
                // a price, not a refusal, and it carries no trace of the number it was asked for.
                foreach ([4417, 7731, 7732, 1000000] as $quantity) {
                    $big = $this->postJson($url, ['from' => '2031-08-12', 'to' => '2031-08-15', 'quantity' => $quantity])->assertOk();
                    $this->assertSame(270 * $quantity, $big->json('total'));
                    $this->assertSame($free->json('unit_price'), $big->json('unit_price'));
                    // P-464 (owner, 25.10): the deposit is multiplied by the quantity, so it is the free answer's per-unit deposit (it was asked for 3) times this one - arithmetic, not stock.
                    $this->assertSame($free->json('deposit') === null ? null : intdiv($free->json('deposit'), 3) * $quantity, $big->json('deposit'));
                }
            }
        }

        $this->assertSame(8, $answered);
    }

    /**
     * @return list<string> every GET address of the storefront host, parameters filled with seeded slugs
     */
    private function storefrontAddresses(): array
    {
        $addresses = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->getDomain() !== config('sites.prokat.host') || ! in_array('GET', $route->methods(), true) || $route->isFallback) {
                continue;
            }

            $uri = $route->uri();
            $uri = preg_replace('~/\{[^}/]+\?\}~', '', $uri);
            $uri = preg_replace_callback('~\{([^}/?]+)\}~', function (array $m) use ($route) {
                // P-317: the retired-address route takes one of a named list; `/ua/contact/` is a
                // 301 like `/ua/` (asserted below by its prefix), so it prints no page.
                if ($m[1] === 'path') {
                    return 'ua/contact';
                }
                // P-318: the same for the retired blog addresses; `/ua/news/` is a 301 and prints no page.
                if ($m[1] === 'blogPath') {
                    return 'ua/news';
                }
                // P-319: the same for the retired landing addresses; `/ru/prokat-na-vykhidni/` is a 301.
                if ($m[1] === 'landingPath') {
                    return 'ru/prokat-na-vykhidni';
                }
                // P-344: the tag page is addressed by the tag's name; the fixture's tag that carries both fleet models.
                if ($m[1] === 'tag') {
                    return 'guard-tag-page';
                }
                // P-345: a brand archive; an unlisted one is a 404 that prints nothing (there is no brand page).
                if ($m[1] === 'brand') {
                    return 'brand-never-listed';
                }
                // P-423: the buyer's account. The link of a letter (`id`, `hash`) is not signed here, so it is a 403 that prints
                // nothing; the reset form takes any token.
                if (in_array($m[1], ['id', 'hash', 'token'], true)) {
                    return $m[1] === 'id' ? '1' : 'walk';
                }
                // P-424: an order of the cabinet. A stranger is sent to the sign-in form before the number is looked at.
                if ($m[1] === 'order') {
                    return '1';
                }
                // P-604: a shared cart's whole set rides in the address. An empty set is taken straight back to
                // the cart with a sentence, which is a page of the storefront like any other and prints no fleet.
                if ($m[1] === 'code') {
                    return 'not-a-set-at-all';
                }
                $this->assertSame('slug', $m[1], "Route {$route->uri()} has a parameter the availability guard does not know how to fill; teach it here, do not skip it.");

                // P-320: a blog post is found by the slug of the fixture's post, not of a product.
                if (str_starts_with((string) $route->getName(), 'prokat.blog.')) {
                    return 'guard-post';
                }

                return str_contains($route->uri(), 'category/') ? 'guard-category' : 'guard-tracked';
            }, $uri);

            $uri = trim($uri, '/');
            $addresses[] = $uri === '' ? '/' : '/'.$uri.'/';
        }

        // Pages and files that must be among them, so an empty walk cannot pass for a clean one.
        $this->assertContains('/', $addresses);
        $this->assertContains('/ru/', $addresses);
        $this->assertContains('/product/guard-tracked/', $addresses);
        $this->assertContains('/ru/category/guard-category/', $addresses);
        // P-344: the tag page is in the walk, in both languages.
        $this->assertContains('/tag/guard-tag-page/', $addresses);
        $this->assertContains('/ru/tag/guard-tag-page/', $addresses);
        // P-342: the five steps of the checkout, in both languages.
        foreach (['', '/ru'] as $prefix) {
            foreach (['/checkout/', '/checkout/delivery/', '/checkout/confirm/', '/checkout/success/', '/checkout/error/'] as $step) {
                $this->assertContains($prefix.$step, $addresses);
            }
        }
        // P-312: the static page route is in the walk (its parameter is filled with the page's slug).
        $this->assertContains('/guard-tracked/', $addresses);
        $this->assertContains('/ru/guard-tracked/', $addresses);
        // P-320: the four blog addresses are in the walk (index and post, in each blog).
        foreach (['uk' => 'turistichniy-prokat-mandrivnyk', 'ru' => 'news'] as $path) {
            $this->assertContains("/{$path}/", $addresses);
            $this->assertContains("/{$path}/guard-post/", $addresses);
        }

        // P-321: the six landing addresses are in the walk (literal routes, so no parameter to fill).
        foreach ((array) config('sites.landings.pages') as $page) {
            foreach ($page['slug'] as $locale => $slug) {
                $this->assertContains(StorefrontUrl::path($locale, $slug), $addresses);
            }
        }

        // P-453: the search has no parameter in its address (the word is in the query string), so the walk meets it without help -
        // but empty. It is walked FULL: the word is in the names of both fleet models, so the page lists their cards.
        $this->assertContains('/search/', $addresses);
        $this->assertContains('/ru/search/', $addresses);
        foreach (['/search/', '/ru/search/'] as $search) {
            $addresses[] = $search.'?query=guard';
        }

        // The second seeded product is a counted model; its page is reached through the same route.
        $addresses[] = '/product/guard-counted/';
        $addresses[] = '/ru/product/guard-counted/';

        return array_values(array_unique($addresses));
    }

    /**
     * P-341: the cart is the page where the visitor's own choice meets the fleet's data. The walk below
     * must therefore see it FULL: an empty cart prints nothing but its frame, and a guard that only ever
     * met the empty cart would pass whatever the filled one printed (the guard has been blind six times,
     * each time on a surface it never reached). One line of the tracked model - its dates are free ones,
     * so the line may echo them without it being the fleet's - and with it the suggestions block: the
     * counted model is tied to the tracked one (see setUp).
     */
    private function fillTheCart(): void
    {
        $this->post($this->at('/cart/add/'), ['product' => 'guard-tracked', 'from' => '2031-08-12', 'to' => '2031-08-15', 'quantity' => 3])->assertRedirect();
    }

    /**
     * P-342: the checkout's later steps answer 200 only to a visitor who has done the earlier ones, so the walk must have
     * done them - or it would meet a redirect and see no page at all (the guard has been blind six times, each time on a
     * surface it never reached). Both languages, so both walks find their state.
     */
    private function fillTheCheckout(): void
    {
        foreach (['', '/ru'] as $prefix) {
            $this->post($this->at($prefix.'/cart/add/'), ['product' => 'guard-tracked', 'from' => '2031-08-12', 'to' => '2031-08-15', 'quantity' => 3])->assertRedirect();
            $this->post($this->at($prefix.'/checkout/'), ['name' => 'Guard Visitor', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
            $this->post($this->at($prefix.'/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        }
    }

    public function test_the_checkout_answers_the_same_for_booked_and_free_dates_at_every_step_and_prints_nothing_of_the_fleet(): void
    {
        $normal = fn (string $html) => (string) preg_replace(
            // P-603: a line's id also rides in the tick that selects it, so it is masked the same way.
            ['~value="[A-Za-z0-9]{40}"~', '~data-line="[a-z0-9]+"~', '~name="line" value="[a-z0-9]+"~', '~name="lines\[\]" value="[a-z0-9]+"~', '~/cart/shared/[A-Za-z0-9_-]+~', '~(\d\d)\.0[578]\b~', '~^(Date|Set-Cookie):.*$~m'],
            ['value="TOKEN"', 'data-line="ID"', 'name="line" value="ID"', 'name="lines[]" value="ID"', '/cart/shared/SET', '$1.MM', '$1: -'],
            $html,
        );
        $markers = ['contacts' => 'name="phone"', 'delivery' => 'name="method"', 'confirm' => 'checkout__line', 'success' => 'checkout__result', 'error' => 'checkout__result'];
        $pages = 0;

        foreach (['guard-tracked', 'guard-counted'] as $slug) {
            foreach (['', '/ru'] as $prefix) {
                $seen = [];
                foreach ([['2031-05-12', '2031-05-15'], ['2031-08-12', '2031-08-15']] as $i => [$from, $to]) {
                    $this->flushSession();
                    $this->post($this->at($prefix.'/cart/add/'), ['product' => $slug, 'from' => $from, 'to' => $to, 'quantity' => 3])->assertRedirect();
                    $responses = [
                        'contacts' => $this->get($this->at($prefix.'/checkout/')),
                        'contacts-sent' => $this->post($this->at($prefix.'/checkout/'), ['name' => 'Guard Visitor', 'phone' => '+38 (050) 123-45-67', 'email' => '']),
                        'delivery' => $this->get($this->at($prefix.'/checkout/delivery/')),
                        'delivery-sent' => $this->post($this->at($prefix.'/checkout/delivery/'), ['method' => 'pickup']),
                        'confirm' => $this->get($this->at($prefix.'/checkout/confirm/')),
                        'confirm-sent' => $this->post($this->at($prefix.'/checkout/confirm/'), ['comment' => '']),
                        'success' => $this->get($this->at($prefix.'/checkout/success/')),
                        'error' => $this->get($this->at($prefix.'/checkout/error/')),
                    ];

                    foreach ($responses as $step => $response) {
                        $sent = str_ends_with($step, '-sent');
                        $this->assertSame($sent ? 303 : 200, $response->getStatusCode(), "{$prefix}/checkout {$step} answered {$response->getStatusCode()}");
                        $everything = $response->getContent()."\n".$response->headers;
                        if (! $sent) {
                            $this->assertNotSame('', trim($response->getContent()), "{$step}: an empty body");
                            $this->assertStringContainsString($markers[$step], $response->getContent(), "{$step} was met without its content");
                        }
                        foreach ([self::INVENTORY_NO, self::NOTE, self::KIT_INVENTORY_NO, ...self::SECRET_NUMBERS] as $secret) {
                            $this->assertDoesNotMatchRegularExpression('~(?<!\d)'.preg_quote($secret, '~').'(?!\d)~', $everything, "{$slug}: the checkout {$step} prints {$secret}");
                        }
                        foreach (self::STOCK_WORDS as $word) {
                            $this->assertStringNotContainsString($word, strtolower($everything), "the checkout {$step} prints {$word}");
                        }
                        $seen[$i][$step] = $normal($everything);
                        $pages++;
                    }
                }
                foreach (array_keys($seen[0]) as $step) {
                    $this->assertSame($seen[1][$step], $seen[0][$step], "{$slug}{$prefix}: the checkout {$step} differs between the booked dates and the free ones");
                }
            }
        }

        $this->assertSame(64, $pages, 'eight answers, two products, two languages, two sets of dates');
        // The busy dates were not refused: the request exists, and the fleet's data stayed behind the backend.
        $this->assertGreaterThanOrEqual(4, Order::query()->where('channel', 'site')->whereNotNull('number')->count());
    }

    public function test_the_cart_answers_the_same_for_booked_and_free_dates_and_for_the_fleets_own_numbers_as_quantities(): void
    {
        $normal = fn (string $html) => (string) preg_replace(
            // P-628: the editor in a card prints the dates as a FIELD holds them, `2031-05-12`, beside the
            // sentence a person reads - so the month is normalised in that shape too. The claim is unchanged:
            // the two carts differ in their dates and in NOTHING else.
            ['~value="[A-Za-z0-9]{40}"~', '~data-line="[a-z0-9]+"~', '~name="line" value="[a-z0-9]+"~', '~name="lines\[\]" value="[a-z0-9]+"~', '~/cart/shared/[A-Za-z0-9_-]+~', '~(\d\d)\.0[578]\b~', '~(203\d)-0[578]-(\d\d)~'],
            ['value="TOKEN"', 'data-line="ID"', 'name="line" value="ID"', 'name="lines[]" value="ID"', '/cart/shared/SET', '$1.MM', '$1-MM-$2'],
            $html,
        );
        $pages = 0;

        foreach (['guard-tracked', 'guard-counted'] as $slug) {
            foreach (['', '/ru'] as $prefix) {
                $seen = [];
                foreach ([['2031-05-12', '2031-05-15'], ['2031-08-12', '2031-08-15']] as $i => [$from, $to]) {
                    $this->flushSession();
                    $this->post($this->at($prefix.'/cart/add/'), ['product' => $slug, 'from' => $from, 'to' => $to, 'quantity' => 3])->assertRedirect();
                    $response = $this->get($this->at($prefix.'/cart/'))->assertOk();
                    $this->assertStringContainsString('cart__line', $response->getContent(), 'a full cart, not an empty frame');
                    $this->assertStringContainsString('cart__suggestions', $response->getContent(), 'the block is there for the busy dates and for the free ones');
                    $everything = $response->getContent()."\n".$response->headers;
                    foreach ([self::INVENTORY_NO, self::NOTE, self::KIT_INVENTORY_NO, ...self::SECRET_NUMBERS] as $secret) {
                        $this->assertDoesNotMatchRegularExpression('~(?<!\\d)'.preg_quote($secret, '~').'(?!\\d)~', $everything, "{$slug}: the cart prints {$secret}");
                    }
                    foreach (self::STOCK_WORDS as $word) {
                        $this->assertStringNotContainsString($word, strtolower($everything), "the cart prints {$word}");
                    }
                    $seen[$i] = $normal($response->getContent());
                    $pages++;
                }
                $this->assertSame($seen[1], $seen[0], "{$slug}: the cart differs between the booked dates and the free ones");

                // The fleet's own numbers as quantities: a line of that many, priced like any other.
                $this->flushSession();
                foreach ([4417, 7731, 7732, 1000000] as $quantity) {
                    $this->post($this->at($prefix.'/cart/add/'), ['product' => $slug, 'from' => '2031-08-12', 'to' => '2031-08-15', 'quantity' => $quantity])->assertRedirect();
                }
                $big = $this->get($this->at($prefix.'/cart/'))->assertOk()->getContent();
                // Same product, same period: one line, the four quantities summed (4417 + 7731 + 7732 + 1000000).
                $this->assertSame(1, substr_count($big, 'data-line='));
                $this->assertStringNotContainsString('cart__invalid', $big);
                $this->assertStringContainsString('value="1019880"', $big);
                $this->assertStringContainsString(number_format(270 * 1019880, 0, '', ' ').' грн', $big);
            }
        }

        $this->assertSame(8, $pages);
    }

    public function test_no_storefront_address_prints_anything_about_the_fleet(): void
    {
        $checked = 0;
        $withWebSite = [];
        $cartPages = 0;
        $tagPages = 0;
        $checkoutPages = [];
        $this->fillTheCart();
        $this->fillTheCheckout();

        foreach ($this->storefrontAddresses() as $path) {
            foreach ([[], ['Accept' => 'application/json']] as $headers) {
                $response = $this->withHeaders($headers)->get($this->at($path));
                // `/ua/...` and the retired landing address (P-319) are redirects and print no page.
                // P-345: ONLY the brand walk may be a 404 (no brand page); a tag page must stay a 200 (P-344).
                // P-676: the language prefix of a path is whatever `config('sites.locales')` says, not
                // `/ru` written out - the walk covers de and en now, and will cover whatever comes next.
                $prefix = '(?:'.implode('|', array_map(
                    static fn (string $p) => '/'.preg_quote($p, '~'),
                    array_filter((array) config('sites.locales')),
                )).')?';
                $expected = str_starts_with($path, '/ua/') || $path === '/ru/prokat-na-vykhidni/' ? 301 : (preg_match('~^'.$prefix.'/brand/~', $path) === 1 ? 404 : 200);
                // P-423 / P-424 / P-426: the pages behind the sign-in (the cabinet, one of its orders and the claim form) send a stranger to the sign-in form; an unsigned letter link is refused.
                if (preg_match('~^'.$prefix.'/account/(orders/\d+/|claim/)?$~', $path) === 1) {
                    $expected = 303;
                } elseif (preg_match('~^'.$prefix.'/account/verify/\d+/~', $path) === 1) {
                    $expected = 403;
                }
                $this->assertSame($expected, $response->getStatusCode(), "{$path} answered {$response->getStatusCode()}");
                // The headers are part of the response too (P-306: a header was the one place the
                // body-only walk could not see).
                $body = $response->getContent()."\n".$response->headers;
                $lower = strtolower($body);

                // P-341: the cart pages must have been met FULL - 200 and a body that holds the line and the suggestions.
                if (preg_match('~^'.$prefix.'/cart/$~', $path) === 1) {
                    $this->assertStringContainsString('cart__line', $body, "{$path} was walked with an empty cart");
                    $this->assertStringContainsString('guard-tracked', $body);
                    $this->assertStringContainsString('cart__suggestions', $body);
                    $cartPages++;
                }

                // P-344: the tag pages met with their cards - 200 and both fleet models on the page, not an empty frame.
                if (str_contains($path, '/tag/') && $headers === []) {
                    $this->assertStringContainsString('/product/guard-tracked/', $body, "{$path} was walked without its list");
                    $this->assertStringContainsString('/product/guard-counted/', $body);
                    $tagPages++;
                }

                // P-453: the search met with a word: both fleet models in the list, not the frame that asks for a word.
                if (str_contains($path, '/search/?query=guard') && $headers === []) {
                    $this->assertStringContainsString('/product/guard-tracked/', $body, "{$path} was walked without its list");
                    $this->assertStringContainsString('/product/guard-counted/', $body);
                }

                // P-342: every step of the checkout met with its content, not with a redirect to an earlier step.
                if (str_contains($path, '/checkout/')) {
                    $this->assertStringContainsString('checkout__', $body, "{$path} was walked without its content");
                    $checkoutPages[$path] = ($checkoutPages[$path] ?? 0) + 1;
                }

                foreach (self::SECRETS as $secret) {
                    $this->assertStringNotContainsString($secret, $body, "{$path} prints fleet data: {$secret}");
                }
                foreach (self::SECRET_NUMBERS as $number) {
                    $this->assertDoesNotMatchRegularExpression("~(?<!\\d){$number}(?!\\d)~", $body, "{$path} prints the number {$number}");
                }
                foreach (self::STOCK_WORDS as $word) {
                    $this->assertStringNotContainsString($word, $lower, "{$path} prints the stock word {$word}");
                }
                if ($headers === [] && $response->getStatusCode() === 200 && in_array('WebSite', $this->jsonLdTypes($this->jsonLdBlocks($response->getContent())), true)) {
                    $withWebSite[] = $path;
                }
                $checked++;
            }
        }

        // P-676: counted per served language, not «both» - the storefront has four of them now
        // ({@see config('sites.locales')}), and a number written out here would have to be edited by
        // every card that adds one, which is exactly what this walk is meant to catch for other people.
        $languages = count((array) config('sites.locales'));

        // P-326: production prints `WebSite` on exactly one page of 454 - the Ukrainian home page.
        $this->assertSame(2 * $languages, $cartPages, 'the cart was walked in every language, as HTML and as JSON');
        $this->assertSame($languages, $tagPages, 'the tag page was walked in every language');
        $this->assertSame(5 * $languages, count($checkoutPages), 'five checkout addresses in each language');
        $this->assertSame([2], array_values(array_unique($checkoutPages)), 'each as HTML and as JSON');
        $this->assertSame(['/'], $withWebSite, 'WebSite is on one page of the storefront, the Ukrainian home page');

        $this->assertGreaterThanOrEqual(14, $checked, 'the guard looked at too few responses to mean anything');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function reachingForTheFleet(): array
    {
        return [
            'availability and fleet namespaces' => ['~Rental\\\\(Availability|Fleet)\\b~'],
            'fleet and booking models' => ['~\\b(FleetUnit\\w*|Occupancy\\w*|CatalogueVariantStock|CatalogueVariantSupplierStock|RentalBooking\\w*|UnitAvailability|BookingConflicts|LostDemand)\\b~'],
            'availability columns' => ['~\\b(is_available|fleet_capacity|tracks_units|blocked_dates)\\b~i'],
            'structured-data stock words' => ['~(InStock|OutOfStock|LimitedAvailability|SoldOut|itemAvailability|schema\\.org/\\w*Stock)~i'],
        ];
    }

    #[DataProvider('reachingForTheFleet')]
    public function test_the_storefront_sources_do_not_reach_for_the_fleet(string $pattern): void
    {
        $files = Finder::create()->files()
            ->in([app_path('Modules/Sites'), resource_path('views/sites'), lang_path()])
            ->name(['*.php', '*.blade.php'])
            ->append([base_path('routes/prokat.php')]);

        $scanned = 0;
        foreach ($files as $file) {
            $scanned++;
            $this->assertDoesNotMatchRegularExpression($pattern, $file->getContents(), "{$file->getPathname()} reaches for availability");
        }

        $this->assertGreaterThanOrEqual(15, $scanned, 'the source guard scanned too few files to mean anything');
    }
}
