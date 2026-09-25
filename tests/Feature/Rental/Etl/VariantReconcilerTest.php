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
            // E-02's derived price columns, populated the way the real
            // CatalogueImporter would: price/used_price already the min
            // among the fixture's variants of each condition, so the
            // cross-check in checkDerivedPrices() starts out agreeing.
            'price' => 5420.0,
            'used_price' => 3500.0,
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
     * варіанта й покажи, що вона це бачить і називає товар." Test-database
     * only, per CLAUDE.md.
     */
    public function test_reconciliation_catches_a_spoiled_variant_price_and_names_the_product(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();

        $variant = CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail();
        $variant->forceFill(['price' => '999.00'])->save();

        $report = (new VariantReconciler($source))->run();

        $this->assertFalse($report->ok);
        $mismatchLines = array_filter($report->lines, fn ($line) => str_contains($line, 'MISMATCH') && str_contains($line, 'price варіантів'));
        $this->assertNotEmpty($mismatchLines, "expected a MISMATCH line about 'сума price варіантів'; got:\n".implode("\n", $report->lines));

        $usedPriceMismatch = array_filter($report->lines, fn ($line) => str_contains($line, 'розбіжність used_price, legacy_id: 100'));
        $this->assertNotEmpty($usedPriceMismatch, "expected the derived used_price check to name product legacy_id=100; got:\n".implode("\n", $report->lines));
    }

    public function test_reconciliation_reports_but_does_not_fail_on_expected_price_drift(): void
    {
        $source = $this->fixture();
        (new VariantImporter($source))->import();

        // Simulate E-05's known drift: catalogue_products.price disagrees
        // with the minimum new-variant price. This must be reported, not
        // treated as a failure — the card is explicit that `price` is
        // allowed to differ, only `used_price` must match everywhere.
        CatalogueProduct::where('legacy_id', 100)->update(['price' => '1.00']);

        $report = (new VariantReconciler($source))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $priceDriftLine = array_filter($report->lines, fn ($line) => str_contains($line, 'price != MIN(variant.price'));
        $this->assertNotEmpty($priceDriftLine);
        $this->assertStringContainsString('100', implode("\n", $priceDriftLine));
    }
}
