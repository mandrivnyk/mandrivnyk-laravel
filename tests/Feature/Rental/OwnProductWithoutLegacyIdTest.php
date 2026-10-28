<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Etl\VariantReconciler;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\CreateCatalogueProduct;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\CreateFleetUnit;
use App\Modules\Rental\Models\BoardGroup;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\Support\Rental\FakeLegacyVariantSource;
use Tests\TestCase;

/**
 * P-127, docs/tasks/P-127-missing-rental-products.md, ADR 0029 "Звуження": a rental model that does
 * not exist in legacy is born here, by hand, with an EMPTY `legacy_id` (that emptiness is the claim
 * "ours, not from legacy"), rentable, unpublished, without variants. Nothing in this file creates such
 * a product any way but the product screen; nothing writes to dev.
 *
 * "Stocksync" in this codebase is the variants/stock import (`VariantImporter`, from
 * shop_stocksync_item), there is no other writer of it.
 */
class OwnProductWithoutLegacyIdTest extends TestCase
{
    use RefreshDatabase;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function category(string $slug = 'tents'): CatalogueCategory
    {
        return CatalogueCategory::create(['sort' => 1, 'is_active' => true, 'slug' => $slug]);
    }

    /** The only way a product is made here: the product screen. */
    private function createOnScreen(string $slug, string $name, ?CatalogueCategory $category, array $overrides = []): CatalogueProduct
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm(array_merge([
                'slug' => $slug,
                'tracks_units' => true,
                'catalogue_category_id' => $category?->id,
                'servicing_days' => 1,
                'translations' => ['ru' => ['name' => $name], 'uk' => ['name' => $name]],
                'tariff' => ['currency' => 'UAH', 'price_next' => 0, 'tier_count' => 14],
            ], $overrides))
            ->call('create')
            ->assertHasNoFormErrors();

        return CatalogueProduct::where('slug', $slug)->firstOrFail();
    }

    private function legacyFixture(): FakeLegacyCatalogueSource
    {
        return (new FakeLegacyCatalogueSource)
            ->addCategory(1, 0, 'Палатки', true, 'Намети')
            ->addProduct(
                productId: 100, prokatId: 900, categoryId: 1, url: 'tent-a', enabled: true,
                prokatName: 'Прокатное название A', productName: 'Базовое название A',
                prokatDescription: null, productDescription: null, productSummary: null, prokatExtraInfo: null,
                depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1, maximumQuantity: 5, bufferDays: 1,
                prices: [1 => 100], priceNext: 60, productPrice: 950.0,
            )
            ->addCategoryLink(100, 1, 0);
    }

    /** @return array<string, mixed> everything that belongs to the product, as stored. */
    private function snapshot(CatalogueProduct $p): array
    {
        return json_decode(json_encode([
            'row' => DB::table('catalogue_products')->where('id', $p->id)->first(),
            'translations' => DB::table('catalogue_product_translations')->where('catalogue_product_id', $p->id)->orderBy('id')->get()->all(),
            'tariffs' => DB::table('rental_tariffs')->where('catalogue_product_id', $p->id)->get()->all(),
            'units' => DB::table('fleet_units')->where('catalogue_product_id', $p->id)->orderBy('id')->get()->all(),
        ]), true);
    }

    public function test_1_a_product_without_legacy_id_is_created_on_the_product_screen_and_stored(): void
    {
        $category = $this->category();

        $product = $this->createOnScreen('hunter-2', 'Hunter 2', $category);

        $this->assertNull(DB::table('catalogue_products')->where('id', $product->id)->value('legacy_id'), 'legacy_id stays empty: that is the claim "ours"');
        $this->assertTrue($product->is_rentable);
        $this->assertFalse($product->is_published);
        $this->assertSame($category->id, $product->catalogue_category_id);
        $this->assertSame(0, DB::table('catalogue_product_variants')->where('catalogue_product_id', $product->id)->count(), 'no variants: no price (ADR 0023)');
        $this->assertNull($product->price);
        $this->assertSame('Hunter 2', DB::table('catalogue_product_translations')->where('catalogue_product_id', $product->id)->where('locale', 'uk')->value('name'));
        $this->assertSame('Hunter 2', DB::table('catalogue_product_translations')->where('catalogue_product_id', $product->id)->where('locale', 'ru')->value('name'));
    }

    public function test_the_create_screen_does_not_let_a_person_type_a_legacy_id(): void
    {
        Livewire::test(CreateCatalogueProduct::class)
            ->fillForm(['slug' => 'sneaky', 'servicing_days' => 1, 'legacy_id' => 777,
                'translations' => ['ru' => ['name' => 'Sneaky']], 'tariff' => ['currency' => 'UAH', 'price_next' => 0, 'tier_count' => 14]])
            ->call('create');

        $this->assertNull(DB::table('catalogue_products')->where('slug', 'sneaky')->value('legacy_id'));
    }

    /**
     * What holds today: the product COUNT is of ETL-owned rows only, and `reportUnowned` names the
     * hand-made products by number without counting them.
     */
    public function test_2_the_product_count_and_the_unowned_line_hold(): void
    {
        (new CatalogueImporter($this->legacyFixture()))->import();
        $imported = CatalogueCategory::where('legacy_id', 1)->firstOrFail();

        $this->createOnScreen('hunter', 'Hunter', $imported);
        $this->createOnScreen('hunter-3', 'Hunter 3', $imported);

        $text = implode("\n", (new CatalogueReconciler($this->legacyFixture()))->run()->lines);

        $this->assertStringContainsString('[OK] catalogue_products (COUNT): legacy=1 app=1', $text, 'the count is of ETL-owned rows only');
        $this->assertStringContainsString('рядків поза ETL (legacy_id IS NULL), не звіряються: 2', $text);
    }

    /** @return list<string> the labels of every red check, the numbers cut off. */
    private function mismatchLabels(): array
    {
        $report = (new CatalogueReconciler($this->legacyFixture()))->run();

        return collect(preg_grep('/^\[MISMATCH\]/', $report->lines))
            ->map(fn (string $l) => preg_replace('/: legacy=.*$/u', '', $l))->sort()->values()->all();
    }

    /**
     * P-128 (was `test_2_known_gap_one_own_product_makes_nine_checks_red`, which pinned nine red checks):
     * one hand-made product, rentable, with the tariff row the screen always makes, and no category,
     * adds nothing to the discrepancies. Its rows sit on the app side only, and the reconciler compares
     * only rows the ETL owns.
     */
    public function test_2_one_own_product_makes_no_check_red(): void
    {
        (new CatalogueImporter($this->legacyFixture()))->import();
        $this->assertTrue((new CatalogueReconciler($this->legacyFixture()))->run()->ok);

        $this->createOnScreen('probe', 'Probe', null, ['translations' => ['ru' => ['name' => 'Probe']]]);
        $this->assertSame(1, DB::table('rental_tariffs')->whereIn('catalogue_product_id', DB::table('catalogue_products')->whereNull('legacy_id')->select('id'))->count(), 'the premise: our product does carry a tariff row');

        $this->assertSame([], $this->mismatchLabels());
        $this->assertTrue((new CatalogueReconciler($this->legacyFixture()))->run()->ok);
    }

    /** P-128: two own products in an ETL-owned category (plus a third without one) were twelve reds before P-128. */
    public function test_2c_two_own_products_in_one_category_make_no_check_red(): void
    {
        (new CatalogueImporter($this->legacyFixture()))->import();
        $imported = CatalogueCategory::where('legacy_id', 1)->firstOrFail();

        $this->createOnScreen('hunter', 'Hunter', $imported);
        $this->createOnScreen('hunter-3', 'Hunter 3', $imported);
        $this->createOnScreen('probe', 'Probe', null, ['translations' => ['ru' => ['name' => 'Probe']]]);

        $this->assertSame([], $this->mismatchLabels());
    }

    /**
     * P-128: the pivot is where a hand-made product lands (since P-129 the screen writes the canonical pair
     * itself; an extra pair comes from the mass action). Its pivot rows must not count against legacy either:
     * pairs, products-with-a-category, categories-with-products, categories-per-product, ADR 0016.
     */
    public function test_2e_pivot_rows_of_own_products_make_no_check_red(): void
    {
        (new CatalogueImporter($this->legacyFixture()))->import();
        $imported = CatalogueCategory::where('legacy_id', 1)->firstOrFail();
        $mine = $this->category('hand-made');

        $a = $this->createOnScreen('hunter', 'Hunter', $imported);
        $b = $this->createOnScreen('hunter-3', 'Hunter 3', $mine);
        // P-129: the screen now writes the canonical pairs itself ([a, imported], [b, mine]); only the extra pair is added by hand.
        $this->assertSame(1, DB::table('catalogue_category_product')->where('catalogue_product_id', $a->id)->count());
        $this->assertSame(1, DB::table('catalogue_category_product')->where('catalogue_product_id', $b->id)->count());
        DB::table('catalogue_category_product')->insert(['catalogue_product_id' => $a->id, 'catalogue_category_id' => $mine->id, 'sort' => 0]);

        $this->assertSame([], $this->mismatchLabels());
    }

    /**
     * P-128, the proof that the narrowing did not switch the checks off: our own product is present AND a
     * legacy-owned value is changed by hand in our database. Each change must still turn its check red.
     *
     * @return array<string, array{0: \Closure, 1: string}>
     */
    public static function legacyDivergences(): array
    {
        $legacyProduct = fn () => DB::table('catalogue_products')->where('legacy_id', 100);

        return [
            'deposit sum' => [fn () => $legacyProduct()->update(['deposit_amount' => 777]), '[MISMATCH] сума застав, грн'],
            'min_rental_days sum' => [fn () => $legacyProduct()->update(['min_rental_days' => 9]), '[MISMATCH] сума min_rental_days'],
            'servicing_days sum' => [fn () => $legacyProduct()->update(['servicing_days' => 9]), '[MISMATCH] сума servicing_days'],
            'is_rentable' => [fn () => $legacyProduct()->update(['is_rentable' => false]), '[MISMATCH] is_rentable=disabled (COUNT)'],
            'slug length' => [fn () => $legacyProduct()->update(['slug' => 'tent-aa']), '[MISMATCH] slug: сума довжин'],
            'translation deleted' => [fn () => DB::table('catalogue_product_translations')->where('locale', 'ru')->whereIn('catalogue_product_id', $legacyProduct()->select('id'))->delete(), '[MISMATCH] catalogue_product_translations, locale=ru (COUNT)'],
            'translation text' => [fn () => DB::table('catalogue_product_translations')->where('locale', 'ru')->whereIn('catalogue_product_id', $legacyProduct()->select('id'))->update(['name' => 'Другое']), '[MISMATCH] name, ru: значень збігається'],
            'tariff deleted' => [fn () => DB::table('rental_tariffs')->whereIn('catalogue_product_id', $legacyProduct()->select('id'))->delete(), '[MISMATCH] rental_tariffs (COUNT)'],
            'price_next' => [fn () => DB::table('rental_tariffs')->whereIn('catalogue_product_id', $legacyProduct()->select('id'))->update(['price_next' => 61]), '[MISMATCH] сума price_next, грн'],
            'tier price' => [fn () => DB::table('rental_tariff_tiers')->update(['price' => 101]), '[MISMATCH] сума price_1..price_14, грн'],
            'category link deleted' => [fn () => DB::table('catalogue_category_product')->whereIn('catalogue_product_id', $legacyProduct()->select('id'))->delete(), '[MISMATCH] catalogue_category_product (COUNT)'],
        ];
    }

    #[DataProvider('legacyDivergences')]
    public function test_2d_a_divergence_from_legacy_still_turns_the_report_red_with_own_products_present(\Closure $break, string $label): void
    {
        (new CatalogueImporter($this->legacyFixture()))->import();
        $imported = CatalogueCategory::where('legacy_id', 1)->firstOrFail();
        $this->createOnScreen('hunter', 'Hunter', $imported);
        $this->createOnScreen('probe', 'Probe', null, ['translations' => ['ru' => ['name' => 'Probe']]]);
        $this->assertSame([], $this->mismatchLabels(), 'green before the change');

        $break();

        $this->assertContains($label, $this->mismatchLabels());
    }

    public function test_3_a_repeated_import_neither_touches_nor_deletes_it(): void
    {
        (new CatalogueImporter($this->legacyFixture()))->import();
        $imported = CatalogueCategory::where('legacy_id', 1)->firstOrFail();
        $own = $this->createOnScreen('nordway', 'Nordway', $imported);
        $ownEmptyCategory = $this->createOnScreen('camp-2', 'Camp 2', $this->category('hand-made'));
        FleetUnit::create(['catalogue_product_id' => $own->id, 'inventory_no' => 'N-1', 'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready]);

        $before = [$this->snapshot($own), $this->snapshot($ownEmptyCategory)];

        (new CatalogueImporter($this->legacyFixture()))->import();
        (new CatalogueImporter($this->legacyFixture()))->import();

        $this->assertSame($before, [$this->snapshot($own), $this->snapshot($ownEmptyCategory)]);
        $this->assertNotNull(CatalogueProduct::find($own->id));
        $this->assertNotNull(CatalogueCategory::where('slug', 'hand-made')->first(), 'a hand-made category is not pruned either');
    }

    /**
     * Seen while writing P-127: if our product sits in a category that legacy later drops, the importer
     * refuses to delete the category (and aborts) instead of orphaning or deleting our product.
     */
    public function test_3b_a_legacy_category_that_our_product_uses_is_not_pruned_from_under_it(): void
    {
        (new CatalogueImporter($this->legacyFixture()))->import();
        $own = $this->createOnScreen('tourist-2', 'Tourist 2', CatalogueCategory::where('legacy_id', 1)->firstOrFail());
        $before = $this->snapshot($own);

        try {
            (new CatalogueImporter(new FakeLegacyCatalogueSource))->import();
            $this->fail('expected the importer to refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to delete store categories still referenced', $e->getMessage());
        }

        $this->assertSame($before, $this->snapshot($own));
    }

    public function test_4_stocksync_does_not_touch_it(): void
    {
        (new CatalogueImporter($this->legacyFixture()))->import();
        $own = $this->createOnScreen('fly-3', 'FLY 3', CatalogueCategory::where('legacy_id', 1)->firstOrFail());
        $before = $this->snapshot($own);
        Location::create(['code' => 'shop', 'name' => 'Магазин (shop)', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        Location::create(['code' => 'storage', 'name' => 'Склад', 'role' => LocationRole::Storage, 'address' => '', 'is_active' => true]);
        $stocksBefore = DB::table('catalogue_variant_supplier_stocks')->count();

        $source = (new FakeLegacyVariantSource)
            ->addVariant(id: 1000, productId: 100, name: 'Стан: новий', sku: 'ART-1', barcode: null, price: 100.0, sort: 0)
            ->addSupplier(1, 'own', 'Власний склад', true)
            ->addSupplier(2, 'terra', 'Terra', true)->addShopStockRow(1000, 3)->addWarehouseStockRow(1000, 4)->addWarehouseSupplierForSku(1000, 2)
            ->addMainSkuId(100, 1000);

        (new VariantImporter($source))->import();
        (new VariantImporter($source))->import();

        $this->assertSame($before, $this->snapshot($own));
        $this->assertSame(0, DB::table('catalogue_product_variants')->where('catalogue_product_id', $own->id)->count());
        $this->assertNull(DB::table('catalogue_products')->where('id', $own->id)->value('main_variant_id'));
        $this->assertSame($stocksBefore + 1, DB::table('catalogue_variant_supplier_stocks')->count(), 'stock went to the legacy product variant only');

        $report = (new VariantReconciler($source))->run();
        $this->assertTrue($report->ok, implode("\n", $report->lines));
    }

    public function test_5_it_is_on_the_board_in_the_tab_of_its_own_category_and_over_http(): void
    {
        $tents = $this->category('tents');
        $bags = $this->category('bags');
        $tentsGroup = BoardGroup::create(['name' => 'Намети-вкладка', 'sort' => 1]);
        $tentsGroup->categories()->attach($tents->id);
        $bagsGroup = BoardGroup::create(['name' => 'Спальники-вкладка', 'sort' => 2]);
        $bagsGroup->categories()->attach($bags->id);

        $own = $this->createOnScreen('hunter-1', 'Hunter Own Tent', $tents);
        FleetUnit::create(['catalogue_product_id' => $own->id, 'inventory_no' => 'H-1', 'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready]);

        $inOwnTab = $this->get(OccupancyBoard::getUrl(['month' => now()->format('Y-m'), 'group' => (string) $tentsGroup->id]));
        $inOwnTab->assertOk()->assertSee('Hunter Own Tent');

        $inOtherTab = $this->get(OccupancyBoard::getUrl(['month' => now()->format('Y-m'), 'group' => (string) $bagsGroup->id]));
        $inOtherTab->assertOk()->assertDontSee('Hunter Own Tent');
    }

    public function test_6_fleet_units_attach_to_it_through_the_fleet_screen(): void
    {
        $own = $this->createOnScreen('hunter-2', 'Hunter 2', $this->category());

        Livewire::test(CreateFleetUnit::class)
            ->fillForm(['catalogue_product_id' => $own->id, 'inventory_no' => 'H2-1', 'size' => null, 'current_location_id' => $this->location->id])
            ->call('create')
            ->assertHasNoFormErrors();
        Livewire::test(CreateFleetUnit::class)
            ->fillForm(['catalogue_product_id' => $own->id, 'inventory_no' => 'H2-2', 'size' => null, 'current_location_id' => $this->location->id])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(2, FleetUnit::where('catalogue_product_id', $own->id)->count());
        $this->assertSame(2, $own->fresh()->capacity(), 'the count comes from the units');
    }

    public function test_6b_a_product_made_without_the_tracking_switch_gets_no_units(): void
    {
        $own = $this->createOnScreen('plain', 'Plain', $this->category(), ['tracks_units' => false]);

        Livewire::test(CreateFleetUnit::class)
            ->fillForm(['catalogue_product_id' => $own->id, 'inventory_no' => 'P-1', 'current_location_id' => $this->location->id])
            ->call('create')
            ->assertHasFormErrors(['catalogue_product_id']);

        $this->assertSame(0, FleetUnit::count());
    }

    public function test_7_the_list_shows_the_legacy_id_empty_for_it_and_filled_for_a_legacy_product_over_http(): void
    {
        (new CatalogueImporter($this->legacyFixture()))->import();
        $own = $this->createOnScreen('camp-2', 'Camp 2', null);
        $legacy = CatalogueProduct::where('legacy_id', 100)->firstOrFail();

        Livewire::test(ListCatalogueProducts::class)
            ->assertCanSeeTableRecords([$own, $legacy])
            ->assertTableColumnStateSet('legacy_id', null, $own)
            ->assertTableColumnStateSet('legacy_id', 100, $legacy)
            ->assertTableColumnVisible('legacy_id');

        $html = $this->get(CatalogueProductResource::getUrl('index'))->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xp = new \DOMXPath($dom);

        $headers = [];
        foreach ($xp->query('//table//thead//th') as $i => $th) {
            $headers[$i] = trim(preg_replace('/\s+/u', ' ', $th->textContent));
        }
        $col = array_search('ID у легасі', array_map(fn ($h) => preg_replace('/^.*endif\]-->\s*/u', '', $h), $headers), true);
        $this->assertNotFalse($col, 'the column header is rendered: '.implode(' | ', $headers));

        $cell = function (int $id) use ($xp, $col): string {
            foreach ($xp->query('//tr') as $tr) {
                if (str_ends_with($tr->getAttribute('wire:key'), ".{$id}") && str_contains($tr->getAttribute('wire:key'), 'table.records.')) {
                    return trim(preg_replace('/\s+/u', ' ', $xp->query('./td', $tr)->item($col)->textContent));
                }
            }
            $this->fail("row {$id} is not rendered");
        };

        $this->assertSame('100', $cell($legacy->id));
        $this->assertSame('', $cell($own->id), 'the legacy id cell of our own product is empty');
    }

    public function test_8_it_is_unpublished_and_no_public_page_lists_it(): void
    {
        $own = $this->createOnScreen('hunter-3', 'Hunter Three Secret', $this->category());
        $this->assertFalse($own->is_published);

        // There is no storefront in this codebase yet (routes/web.php is the stub "welcome" page), so
        // this is all that can be said: the flag is off and the public entry point does not name it.
        auth()->logout();
        $this->get('/')->assertOk()->assertDontSee('Hunter Three Secret');
    }
}
