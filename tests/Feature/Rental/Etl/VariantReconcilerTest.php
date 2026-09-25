<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Etl\VariantReconciler;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Rental\FakeLegacyVariantSource;
use Tests\TestCase;

/**
 * docs/tasks/E-06-product-variants-etl.md, "Готово, коли": "звірка вміє
 * не зійтися". Runs entirely on the test database (`artisan test`), never
 * on dev — CLAUDE.md, "Писати в базу застосунку можна лише через тестову
 * базу."
 */
class VariantReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private function makeLocations(): void
    {
        Location::firstOrCreate(['code' => 'shop'], ['name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        Location::firstOrCreate(['code' => 'storage'], ['name' => 'Склад', 'role' => LocationRole::Storage, 'address' => '', 'is_active' => true]);
    }

    private function makeProduct(int $legacyId): CatalogueProduct
    {
        $category = CatalogueCategory::create(['sort' => $legacyId, 'is_active' => true]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => "product-{$legacyId}",
            'status' => 'enabled',
            'max_quantity' => 1,
            'servicing_days' => 0,
            'legacy_id' => $legacyId,
        ]);
    }

    private function fixture(): FakeLegacyVariantSource
    {
        $this->makeLocations();
        $this->makeProduct(100);

        $source = new FakeLegacyVariantSource;
        $source->addVariant(id: 1000, productId: 100, name: 'Стан: б/в', sku: 'ART-1000', barcode: null, price: 3500.0, available: true, sort: 0);
        $source->addVariant(id: 1001, productId: 100, name: 'Стан: новий', sku: 'ART-1001', barcode: null, price: 5420.0, available: true, sort: 1);
        $source->addSupplier(1, 'own', 'Власний склад', true);

        return $source;
    }

    public function test_reconciliation_passes_on_a_correctly_imported_fixture(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();

        $report = (new VariantReconciler($source))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
    }

    /**
     * E-06, "Готово, коли": "звірка вміє не зійтися: спотвори ціну одного
     * варіанта й покажи, що вона це бачить." Naming the product came from
     * the derived-price cross-check, which P-15 removed together with the
     * columns it compared against. Test-database only, per CLAUDE.md.
     */
    public function test_reconciliation_catches_a_spoiled_variant_price(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();

        $variant = CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail();
        $variant->forceFill(['price' => '999.00'])->save();

        $report = (new VariantReconciler($source))->run();

        $this->assertFalse($report->ok);
        $mismatchLines = array_filter($report->lines, fn ($line) => str_contains($line, 'MISMATCH') && str_contains($line, 'price варіантів'));
        $this->assertNotEmpty($mismatchLines, "expected a MISMATCH line about 'сума price варіантів'; got:\n".implode("\n", $report->lines));
    }

    /**
     * The check above is passed by the sum alone: changing one price changes
     * it. A **swap** does not — two variants exchange prices and both the
     * count and the sum stay identical. Only the row-by-row comparison added
     * on review of `P-15` catches this, and it names the legacy ids.
     */
    public function test_reconciliation_catches_two_variants_with_swapped_prices(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();

        $used = CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail();
        $new = CatalogueProductVariant::where('legacy_id', 1001)->firstOrFail();

        $used->forceFill(['price' => '5420.00'])->save();
        $new->forceFill(['price' => '3500.00'])->save();

        $report = (new VariantReconciler($source))->run();

        $lines = implode("\n", $report->lines);

        $this->assertFalse($report->ok, "a price swap must not pass; got:\n".$lines);
        $this->assertStringContainsString('сума price варіантів, грн: legacy=8920.00 app=8920.00', $lines, 'the sum is deliberately unchanged — that is the whole point');
        $this->assertStringContainsString('price: значень збігається', $lines);
        $this->assertStringContainsString('1000, 1001', $lines, 'both offending legacy ids must be named');
    }
}
