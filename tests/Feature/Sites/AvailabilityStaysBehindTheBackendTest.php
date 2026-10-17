<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueVariantStock;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\CreatesStorefrontRecords;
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
    use CreatesRealOrder;
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const INVENTORY_NO = 'ZZGUARD-INV-5521';

    private const NOTE = 'ZZGUARD-NOTE-5522';

    /** Values that exist only in the fleet fixture; none of them may be printed. */
    private const SECRETS = [
        self::INVENTORY_NO, self::NOTE,
        '2031-07-12', '2031-07-15', '12.07.2031', '15.07.2031', '12/07/2031', '2031-07-1',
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
            'catalogue_product_id' => $tracked->id, 'inventory_no' => self::INVENTORY_NO, 'size' => null,
            'condition_note' => self::NOTE, 'current_location_id' => $depot->id,
            'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
        $booking = RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $tracked->id,
            'quantity' => 7, 'date_from' => '2031-07-12', 'date_to' => '2031-07-15',
            'billed_days' => 3, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 3,
            'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $depot->id, 'return_location_id' => $depot->id,
        ]);
        Occupancy::create([
            'catalogue_product_id' => $tracked->id, 'fleet_unit_id' => $unit->id, 'location_id' => $depot->id,
            'cause' => OccupancyCause::Booking, 'booking_id' => $booking->id,
            'planned_from' => '2031-07-12', 'planned_to' => '2031-07-15',
        ]);
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $tracked->id, 'condition' => 'new', 'price' => 100, 'is_available' => false, 'sort' => 0,
        ]);
        CatalogueVariantStock::create(['catalogue_product_variant_id' => $variant->id, 'location_id' => $depot->id, 'quantity' => 7731]);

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
                $this->assertSame('slug', $m[1], "Route {$route->uri()} has a parameter the availability guard does not know how to fill; teach it here, do not skip it.");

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

        // The second seeded product is a counted model; its page is reached through the same route.
        $addresses[] = '/product/guard-counted/';
        $addresses[] = '/ru/product/guard-counted/';

        return array_values(array_unique($addresses));
    }

    public function test_no_storefront_address_prints_anything_about_the_fleet(): void
    {
        $checked = 0;

        foreach ($this->storefrontAddresses() as $path) {
            foreach ([[], ['Accept' => 'application/json']] as $headers) {
                $response = $this->withHeaders($headers)->get($this->at($path));
                // `/ua/` is the one address that is a redirect and prints no page.
                $this->assertSame(str_starts_with($path, '/ua/') ? 301 : 200, $response->getStatusCode(), "{$path} answered {$response->getStatusCode()}");
                $body = $response->getContent();
                $lower = strtolower($body);

                foreach (self::SECRETS as $secret) {
                    $this->assertStringNotContainsString($secret, $body, "{$path} prints fleet data: {$secret}");
                }
                foreach (self::SECRET_NUMBERS as $number) {
                    $this->assertDoesNotMatchRegularExpression("~(?<!\\d){$number}(?!\\d)~", $body, "{$path} prints the number {$number}");
                }
                foreach (self::STOCK_WORDS as $word) {
                    $this->assertStringNotContainsString($word, $lower, "{$path} prints the stock word {$word}");
                }
                $checked++;
            }
        }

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
