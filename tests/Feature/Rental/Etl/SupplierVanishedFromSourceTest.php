<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\LegacyVariantSource;
use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueVariantSupplierStock;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Rental\FakeLegacyVariantSource;
use Tests\TestCase;

/**
 * P-418: the P-331 rule applied to suppliers. A supplier the source no longer has is named by
 * legacy_id, the run ends red, and it is removed only with `--prune-stale` and only when no stock
 * row points at it. All data is invented.
 */
class SupplierVanishedFromSourceTest extends TestCase
{
    use RefreshDatabase;

    private function source(bool $withoutSupplier5 = false): FakeLegacyVariantSource
    {
        $source = (new FakeLegacyVariantSource)
            ->addVariant(id: 1000, productId: 100, name: 'Новий', sku: 'A-1000', barcode: null, price: 100.0, available: true, sort: 0)
            ->addSupplier(4, 'a', 'Перший')
            ->addSupplier(6, 'b', 'Другий');
        $withoutSupplier5 || $source->addSupplier(5, 'c', 'Зайвий');

        return $source;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        CatalogueProduct::create([
            'catalogue_category_id' => $category->id, 'slug' => 'p418', 'is_rentable' => true,
            'is_published' => true, 'servicing_days' => 0, 'legacy_id' => 100,
        ]);
        (new VariantImporter($this->source()))->import();
    }

    public function test_a_default_run_names_the_vanished_supplier_and_removes_nothing(): void
    {
        $summary = (new VariantImporter($this->source(withoutSupplier5: true)))->import();

        $this->assertSame([5], $summary->vanishedSuppliers);
        $this->assertSame(0, $summary->vanishedSuppliersPruned);
        $this->assertSame(3, Supplier::count());
    }

    public function test_nothing_vanished_means_an_empty_list(): void
    {
        $this->assertSame([], (new VariantImporter($this->source()))->import()->vanishedSuppliers);
    }

    public function test_our_own_supplier_without_legacy_id_is_never_a_vanished_one(): void
    {
        Supplier::create(['code' => 'own', 'name' => 'Свій', 'is_active' => true]);

        $this->assertSame([], (new VariantImporter($this->source()))->import()->vanishedSuppliers);
    }

    public function test_prune_removes_a_free_supplier_and_says_who(): void
    {
        $summary = (new VariantImporter($this->source(withoutSupplier5: true)))->import(pruneStale: true);

        $this->assertSame(1, $summary->vanishedSuppliersPruned);
        $this->assertSame(0, $summary->vanishedSuppliersRemaining());
        $this->assertSame([5 => 'Зайвий'], $summary->vanishedSuppliersPrunedNames);
        $this->assertSame([4, 6], Supplier::orderBy('legacy_id')->pluck('legacy_id')->all());
    }

    public function test_prune_keeps_and_names_a_supplier_a_stock_row_points_at(): void
    {
        CatalogueVariantSupplierStock::create([
            'catalogue_product_variant_id' => CatalogueProductVariant::where('legacy_id', 1000)->value('id'),
            'supplier_id' => Supplier::where('legacy_id', 5)->value('id'),
            'quantity' => 3,
        ]);

        $summary = (new VariantImporter($this->source(withoutSupplier5: true)))->import(pruneStale: true);

        $this->assertSame(0, $summary->vanishedSuppliersPruned);
        $this->assertSame([5 => ['catalogue_variant_supplier_stocks']], $summary->vanishedSuppliersBlocked);
        $this->assertNotNull(Supplier::where('legacy_id', 5)->first());
    }

    public function test_the_command_ends_red_and_names_the_id_until_pruning_is_allowed(): void
    {
        $this->app->instance(LegacyVariantSource::class, $this->source(withoutSupplier5: true));

        $this->artisan('rental:catalogue:variants:import')
            ->expectsOutputToContain('Suppliers no longer in the source (shop_stocksync_supplier.id): 1, legacy_id: 5')
            ->assertFailed();
        $this->assertSame(3, Supplier::count());

        $this->artisan('rental:catalogue:variants:import', ['--prune-stale' => true])
            ->expectsOutputToContain('removed: legacy_id 5 (Зайвий)')
            ->assertSuccessful();
        $this->assertSame(2, Supplier::count());
    }

    public function test_the_command_ends_red_for_a_held_supplier_even_with_prune(): void
    {
        CatalogueVariantSupplierStock::create([
            'catalogue_product_variant_id' => CatalogueProductVariant::where('legacy_id', 1000)->value('id'),
            'supplier_id' => Supplier::where('legacy_id', 5)->value('id'),
            'quantity' => 3,
        ]);
        $this->app->instance(LegacyVariantSource::class, $this->source(withoutSupplier5: true));

        $this->artisan('rental:catalogue:variants:import', ['--prune-stale' => true])
            ->expectsOutputToContain('kept, held by catalogue_variant_supplier_stocks: legacy_id 5')
            ->assertFailed();
    }

    public function test_the_command_is_green_when_nothing_vanished(): void
    {
        $this->app->instance(LegacyVariantSource::class, $this->source());

        $this->artisan('rental:catalogue:variants:import')
            ->expectsOutputToContain('Suppliers no longer in the source: 0')
            ->assertSuccessful();
    }
}
