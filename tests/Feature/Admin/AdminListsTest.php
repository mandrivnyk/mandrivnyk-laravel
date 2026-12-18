<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Modules\Content\Filament\Resources\BlogPosts\Pages\ListBlogPosts;
use App\Modules\Content\Filament\Resources\StaticPages\Pages\ListStaticPages;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Filament\Resources\Clients\Pages\ListClients;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Filament\Resources\OrderStatusLabels\Pages\ListOrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Pages\RentalCatalogue;
use App\Modules\Rental\Filament\Resources\BoardGroups\Pages\ListBoardGroups;
use App\Modules\Rental\Filament\Resources\BoardMarks\Pages\ListBoardMarks;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\ListCatalogueCategories;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Filament\Resources\Deposits\Pages\ListDeposits;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Filament\Resources\Locations\Pages\ListLocations;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CurrentShopSetting;
use App\Modules\Suppliers\Filament\Resources\StockSyncSuppliers\Pages\ListStockSyncSuppliers;
use Filament\Support\Enums\Width;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * P-77: width and page size belong to the panel, not to screens.
 */
class AdminListsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function addProducts(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->seq++;
            $product = CatalogueProduct::create([
                'slug' => "p77-product-{$this->seq}", 'is_rentable' => true,
                'servicing_days' => 1,
            ]);
            foreach ([VariantCondition::New, VariantCondition::Used] as $condition) {
                CatalogueProductVariant::create([
                    'catalogue_product_id' => $product->id, 'condition' => $condition, 'price' => 1000 + $this->seq,
                ]);
            }
        }
    }

    private function addClients(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->seq++;
            Client::create([
                'name' => "Клієнт {$this->seq}", 'phone' => sprintf('+38050%07d', $this->seq),
                'phone_key' => sprintf('50%07d', $this->seq), 'source_site' => 'prokat',
            ]);
        }
    }

    private function rows(string $html): int
    {
        return preg_match_all('/<tr[^>]*class="[^"]*\bfi-ta-row\b/', $html);
    }

    /** @return array{0: int, 1: int} rows rendered, queries run */
    private function measure(string $url): array
    {
        DB::flushQueryLog();
        app(CurrentShopSetting::class)->forget(); // P-286: every measured request asks for the grid, as a request of its own does
        DB::enableQueryLog();
        $response = $this->actingAs(User::factory()->fullAccess()->create())->get($url);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $response->assertOk();

        return [$this->rows($response->getContent()), $queries];
    }

    public function test_the_panel_sets_the_width_and_no_screen_overrides_it(): void
    {
        // P-158: the order card's width is the user's own choice, but it is drawn by the card
        // inside the component, not by the page, so no screen is an exception any more.
        $exceptions = [];
        $offenders = [];
        foreach (['app/Modules', 'app/Filament'] as $dir) {
            if (! is_dir(base_path($dir))) {
                continue;
            }
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir)));
            foreach ($files as $file) {
                if ($file->getExtension() === 'php' && ! in_array($file->getPathname(), $exceptions, true) && preg_match('/\$maxContentWidth|function\s+getMaxContentWidth/', file_get_contents($file->getPathname()))) {
                    $offenders[] = $file->getPathname();
                }
            }
        }

        $this->assertSame([], $offenders, 'a screen sets its own width');
        $this->assertSame(Width::Full, filament()->getPanel('admin')->getMaxContentWidth());
    }

    public function test_orders_and_catalogue_stay_full_width(): void
    {
        $user = User::factory()->fullAccess()->create();

        foreach ([RentalCatalogue::getUrl(), OrderResource::getUrl('index')] as $url) {
            $this->actingAs($user)->get($url)->assertOk()->assertSee('fi-width-'.Width::Full->value, false);
        }
    }

    public function test_orders_start_at_25_and_every_other_list_at_50(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        $others = [ListCatalogueProducts::class, ListCatalogueCategories::class, ListLocations::class, ListClients::class, RentalCatalogue::class];

        foreach ([ListOrders::class, ...$others] as $page) {
            $table = Livewire::test($page)->instance()->getTable();
            $this->assertContains(25, $table->getPaginationPageOptions(), $page);
            $this->assertContains(50, $table->getPaginationPageOptions(), $page);
        }

        $this->assertSame(25, Livewire::test(ListOrders::class)->instance()->getTable()->getDefaultPaginationPageOption());
        foreach ($others as $page) {
            $this->assertSame(50, Livewire::test($page)->instance()->getTable()->getDefaultPaginationPageOption(), $page);
        }
    }

    public function test_the_first_page_of_orders_shows_25_rows_over_http(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $client = Client::create([
                'name' => "Клієнт {$i}", 'phone' => sprintf('+38050%07d', $i),
                'phone_key' => sprintf('50%07d', $i), 'source_site' => 'prokat',
            ]);
            Order::create([
                'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Returned,
                'channel' => OrderChannel::Site, 'currency' => 'UAH', 'total_amount' => 1750,
                'discount_amount' => 0, 'shipping_amount' => 0, 'legacy_id' => 5000 + $i,
            ]);
        }

        [$rows] = $this->measure(OrderResource::getUrl('index'));

        $this->assertSame(25, $rows);
    }

    public function test_the_first_page_of_products_shows_50_rows_over_http(): void
    {
        $this->addProducts(60);

        [$rows] = $this->measure(CatalogueProductResource::getUrl('index'));

        $this->assertSame(50, $rows);
    }

    public function test_query_count_does_not_grow_from_10_to_50_rows(): void
    {
        $this->addProducts(10);
        $this->addClients(10);
        $products10 = $this->measure(CatalogueProductResource::getUrl('index'));
        $catalogue10 = $this->measure(RentalCatalogue::getUrl());
        $clients10 = $this->measure(ClientResource::getUrl('index'));

        $this->addProducts(40);
        $this->addClients(40);
        $products50 = $this->measure(CatalogueProductResource::getUrl('index'));
        $catalogue50 = $this->measure(RentalCatalogue::getUrl());
        $clients50 = $this->measure(ClientResource::getUrl('index'));

        fwrite(STDERR, sprintf("\nP77 queries products %d/%d catalogue %d/%d clients %d/%d\n",
            $products10[1], $products50[1], $catalogue10[1], $catalogue50[1], $clients10[1], $clients50[1]));

        $this->assertSame(10, $products10[0]);
        $this->assertSame(50, $products50[0]);
        $this->assertSame(50, $catalogue50[0]);
        $this->assertSame(50, $clients50[0]);
        $this->assertSame($products10[1], $products50[1], 'products');
        $this->assertSame($catalogue10[1], $catalogue50[1], 'catalogue');
        $this->assertSame($clients10[1], $clients50[1], 'clients');
    }

    /**
     * P-80: every list of the panel, taken from the panel itself — the index page
     * of each resource and each panel page that holds a table — so a new screen
     * lands in the rule without anyone remembering it.
     *
     * @return list<class-string>
     */
    private function panelLists(): array
    {
        $panel = filament()->getPanel('admin');
        $lists = [];
        foreach ($panel->getResources() as $resource) {
            $index = $resource::getPages()['index'] ?? null;
            if ($index !== null) {
                $lists[] = $index->getPage();
            }
        }
        foreach ($panel->getPages() as $page) {
            if (is_subclass_of($page, HasTable::class)) {
                $lists[] = $page;
            }
        }

        return $lists;
    }

    /**
     * The one column per list that stays: it names the row, and with every
     * column hidden there would be nothing to click. A list absent here has no
     * exception at all. `visible` is the number of columns shown by default
     * (measured 2026-10-03, before P-80): the card changed who may be switched
     * off, not what is shown.
     */
    private const COLUMN_RULES = [
        ListOrders::class => ['keeps' => 'number', 'visible' => 6],
        ListCatalogueProducts::class => ['keeps' => 'name', 'visible' => 14],   // P-579 added «Без назви», shown by default on purpose; P-675 the Russian tick (de and en come hidden)
        RentalCatalogue::class => ['keeps' => 'name', 'visible' => 8],   // P-675: the Russian tick beside the Ukrainian one
        ListClients::class => ['keeps' => 'name', 'visible' => 5],
        ListCatalogueCategories::class => ['keeps' => 'name', 'visible' => 5],
        ListLocations::class => ['keeps' => 'name', 'visible' => 6],
        ListStockSyncSuppliers::class => ['keeps' => 'name', 'visible' => 4],
        ListOrderStatusLabels::class => ['keeps' => 'code', 'visible' => 6],
        ListFleetUnits::class => ['keeps' => 'inventory_no', 'visible' => 6],
        ListBookingIssuance::class => ['keeps' => 'id', 'visible' => 11],
        ListBoardGroups::class => ['keeps' => 'name', 'visible' => 2],
        ListBoardMarks::class => ['keeps' => 'code', 'visible' => 4],
        ListRoles::class => ['keeps' => 'name', 'visible' => 4],
        ListUsers::class => ['keeps' => 'name', 'visible' => 4],
        ListDeposits::class => ['keeps' => 'order.number', 'visible' => 7],
        // P-597 added «У смужці й футері» - the owner's own set of information pages, switchable off like the rest.
        ListStaticPages::class => ['keeps' => 'name', 'visible' => 5],
        // P-631: the picture of a post and the title that says which post it is; the title stays, the rest go.
        ListBlogPosts::class => ['keeps' => 'title', 'visible' => 5],
    ];

    public function test_every_column_of_every_list_can_be_switched_off_except_the_one_that_names_the_row(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        $lists = $this->panelLists();
        $this->assertNotEmpty($lists);

        foreach ($lists as $page) {
            $rule = self::COLUMN_RULES[$page] ?? ['keeps' => null, 'visible' => null];
            $stuck = [];
            $visible = 0;
            foreach (Livewire::test($page)->instance()->getTable()->getColumns() as $name => $column) {
                if (! $column->isToggledHiddenByDefault()) {
                    $visible++;
                }
                if (! $column->isToggleable() && $name !== $rule['keeps']) {
                    $stuck[] = $name;
                }
                if ($name === $rule['keeps']) {
                    $this->assertFalse($column->isToggleable(), "{$page}: {$name} must stay");
                }
            }

            $this->assertSame([], $stuck, "{$page}: columns that show a checkbox the manager cannot clear");
            $this->assertArrayHasKey($page, self::COLUMN_RULES, "{$page}: a list with no recorded exception and default count");
            $this->assertSame($rule['visible'], $visible, "{$page}: shown by default");
        }

        $this->assertEqualsCanonicalizing(array_keys(self::COLUMN_RULES), $lists, 'the rules name lists the panel does not have');
    }
}
