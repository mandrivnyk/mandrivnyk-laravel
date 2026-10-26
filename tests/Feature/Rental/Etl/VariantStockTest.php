<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Etl\VariantReconciler;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rental\FakeLegacyVariantSource;
use Tests\TestCase;

/**
 * P-483: `shop_product_skus.count` travels into `catalogue_product_variants.stock`, NULL stays NULL (a used piece, not
 * counted - 176 of 176 NULLs are used variants in legacy, measured 2026-10-26) and the reconciliation sees it.
 */
class VariantStockTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): FakeLegacyVariantSource
    {
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        CatalogueProduct::create(['catalogue_category_id' => $category->id, 'slug' => 'p-100', 'is_rentable' => true, 'servicing_days' => 0, 'legacy_id' => 100]);

        $source = new FakeLegacyVariantSource;
        $source->addVariant(id: 1000, productId: 100, name: 'Стан: б/в', sku: 'A-1000', barcode: null, price: 3500.0, count: null);
        $source->addVariant(id: 1001, productId: 100, name: 'Стан: новий', sku: 'A-1001', barcode: null, price: 5420.0, count: 100);
        $source->addVariant(id: 1002, productId: 100, name: 'Стан: новий 2', sku: 'A-1002', barcode: null, price: 5420.0, count: 0);
        $source->addVariant(id: 1003, productId: 100, name: 'Стан: новий 3', sku: 'A-1003', barcode: null, price: 5420.0, count: 7);
        $source->addSupplier(1, 'own', 'Власний склад', true);

        return $source;
    }

    private function stocks(): array
    {
        return DB::table('catalogue_product_variants')->orderBy('legacy_id')->pluck('stock', 'legacy_id')->all();
    }

    public function test_the_count_is_carried_over_and_null_stays_null_not_zero(): void
    {
        (new VariantImporter($this->fixture()))->import();

        $stocks = $this->stocks();
        $this->assertNull($stocks[1000], 'a used piece is not counted: NULL, never 0');
        $this->assertSame(100, $stocks[1001]);
        $this->assertSame(0, $stocks[1002]);
        $this->assertSame(7, $stocks[1003]);
    }

    public function test_a_second_run_changes_nothing_and_a_changed_count_is_taken(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();
        $before = DB::table('catalogue_product_variants')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        (new VariantImporter($source))->import();
        $this->assertSame($before, DB::table('catalogue_product_variants')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'idempotent: nothing updated');

        $changed = $this->fixture2();
        (new VariantImporter($changed))->import();
        $this->assertSame(3, $this->stocks()[1003]);
    }

    private function fixture2(): FakeLegacyVariantSource
    {
        $source = new FakeLegacyVariantSource;
        $source->addVariant(id: 1000, productId: 100, name: 'Стан: б/в', sku: 'A-1000', barcode: null, price: 3500.0, count: null);
        $source->addVariant(id: 1001, productId: 100, name: 'Стан: новий', sku: 'A-1001', barcode: null, price: 5420.0, count: 100);
        $source->addVariant(id: 1002, productId: 100, name: 'Стан: новий 2', sku: 'A-1002', barcode: null, price: 5420.0, count: 0);
        $source->addVariant(id: 1003, productId: 100, name: 'Стан: новий 3', sku: 'A-1003', barcode: null, price: 5420.0, count: 3);
        $source->addSupplier(1, 'own', 'Власний склад', true);

        return $source;
    }

    public function test_reconciliation_passes_and_names_the_three_stock_counts(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();

        $report = (new VariantReconciler($source))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $text = implode("\n", $report->lines);
        $this->assertStringContainsString('stock > 0 (COUNT)', $text);
        $this->assertStringContainsString('stock = 0 (COUNT)', $text);
        $this->assertStringContainsString('stock IS NULL (COUNT)', $text);
        $this->assertStringContainsString('stock: значень збігається', $text);
    }

    public function test_reconciliation_goes_red_when_one_stock_is_spoiled(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();
        CatalogueProductVariant::where('legacy_id', 1001)->update(['stock' => 99]);

        $report = (new VariantReconciler($source))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('розбіжність, legacy_id: 1001', implode("\n", $report->lines));
    }

    public function test_reconciliation_goes_red_when_null_became_zero(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();
        CatalogueProductVariant::where('legacy_id', 1000)->update(['stock' => 0]);

        $report = (new VariantReconciler($source))->run();

        $this->assertFalse($report->ok, 'NULL read as zero is a mismatch, not a match');
    }
}
