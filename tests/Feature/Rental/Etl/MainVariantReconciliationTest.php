<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\Support\Rental\FakeLegacyVariantSource;
use Tests\TestCase;

/**
 * P-34, docs/tasks/P-34-main-variant.md: `catalogue_products.main_variant_id`.
 * `CatalogueReconcilerTest` covers everything `CatalogueImporter` alone
 * writes; this file is separate because `main_variant_id` needs both
 * `CatalogueImporter` *and* `VariantImporter` to have run — same reasoning
 * `RentalCatalogueVerifyAllCommandTest` gives for wiring the two together.
 */
class MainVariantReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function catalogueFixture(): FakeLegacyCatalogueSource
    {
        return (new FakeLegacyCatalogueSource)
            ->addCategory(1, 0, 'Палатки', true, 'Намети')
            ->addProduct(
                productId: 100, prokatId: 900, categoryId: 1, url: 'tent-a',
                enabled: true,
                prokatName: 'Прокатное название A', productName: 'Базовое название A',
                prokatDescription: 'Опис A', productDescription: null,
                productSummary: null, prokatExtraInfo: null,
                depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
                maximumQuantity: 5, bufferDays: 1,
                prices: [1 => 100], priceNext: 60,
                productPrice: 950.0,
                // P-34: main variant is 1001, the cheaper new variant.
                mainSkuId: 1001, mainSkuExists: true,
            )
            ->addProduct(
                productId: 101, prokatId: 901, categoryId: 1, url: 'tent-b',
                enabled: true,
                prokatName: null, productName: 'Базовое название B',
                prokatDescription: null, productDescription: null,
                productSummary: null, prokatExtraInfo: null,
                depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
                maximumQuantity: 1, bufferDays: 0,
                prices: [1 => 50], priceNext: 10,
                // P-34: dangling reference — sku_id filled, row gone.
                mainSkuId: 9999, mainSkuExists: false,
            )
            ->addCategoryLink(100, 1, 0)
            ->addCategoryLink(101, 1, 1);
    }

    private function variantFixture(): FakeLegacyVariantSource
    {
        $source = new FakeLegacyVariantSource;
        $source->addVariant(id: 1000, productId: 100, name: 'Стан: б/в', sku: 'ART-1000', barcode: null, price: 3500.0, available: true, sort: 0);
        $source->addVariant(id: 1001, productId: 100, name: 'Стан: новий, дешевший', sku: 'ART-1001', barcode: null, price: 4000.0, available: true, sort: 1);
        $source->addVariant(id: 1002, productId: 100, name: 'Стан: новий, дорожчий', sku: 'ART-1002', barcode: null, price: 5420.0, available: true, sort: 2);
        $source->addMainSkuId(100, 1001);
        $source->addMainSkuId(101, 9999);

        return $source;
    }

    private function importBoth(): void
    {
        (new CatalogueImporter($this->catalogueFixture()))->import();
        (new VariantImporter($this->variantFixture()))->import();
    }

    public function test_reconciliation_passes_when_main_variant_matches_the_cheapest_new_one(): void
    {
        $this->importBoth();

        $report = (new CatalogueReconciler($this->catalogueFixture()))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $lines = implode("\n", $report->lines);
        $this->assertStringContainsString('[OK] main_variant_id заповнено (COUNT): legacy=1 app=1', $lines);
        $this->assertStringContainsString('товари з висячим shop_product.sku_id', $lines);
        $this->assertStringContainsString('legacy_id: 101 (1)', $lines);
        $this->assertStringContainsString(
            'товарів, де ціна головного варіанта ≠ мінімальна серед нових варіантів (P-15 vs легасі, не помилка): 0',
            $lines,
        );
    }

    public function test_reconciliation_fails_when_main_variant_id_is_hand_edited(): void
    {
        $this->importBoth();

        $product = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $otherVariant = CatalogueProductVariant::where('legacy_id', 1002)->firstOrFail();
        $product->forceFill(['main_variant_id' => $otherVariant->id])->save();

        $report = (new CatalogueReconciler($this->catalogueFixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('main_variant_id → shop_product_skus.id', implode("\n", $report->lines));
    }

    public function test_reconciliation_catches_a_main_variant_pointing_at_another_products_variant(): void
    {
        $this->importBoth();

        // Force product 101's main_variant_id onto one of product 100's
        // variants — the exact shape P-34 asks the reconciler to prove is 0
        // on real data, not merely assume.
        $product101 = CatalogueProduct::where('legacy_id', 101)->firstOrFail();
        $foreignVariant = CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail();
        $product101->forceFill(['main_variant_id' => $foreignVariant->id])->save();

        $report = (new CatalogueReconciler($this->catalogueFixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString(
            '[MISMATCH] main_variant_id указує на варіант чужого товару, порушень: legacy=0 app=1',
            implode("\n", $report->lines),
        );
    }

    public function test_price_mismatch_between_main_variant_and_p15_minimum_is_reported_but_does_not_fail(): void
    {
        $this->importBoth();

        // Repoint product 100's main variant at the pricier new variant —
        // P-15's derived price (min among new variants) stays 4000
        // (variant 1001), the main variant's own price is now 5420: a real
        // disagreement, which P-34 says is informational, not a mismatch.
        $product = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $pricierVariant = CatalogueProductVariant::where('legacy_id', 1002)->firstOrFail();
        $product->forceFill(['main_variant_id' => $pricierVariant->id])->save();

        $report = (new CatalogueReconciler($this->catalogueFixture()))->run();

        // Hand-editing main_variant_id away from shop_product.sku_id (1001)
        // also fails the unrelated value-level check above — expected, and
        // not what this test is about. What matters here is that the price
        // line appears and names product 100, regardless of $report->ok.
        $lines = implode("\n", $report->lines);
        $this->assertStringContainsString(
            'товарів, де ціна головного варіанта ≠ мінімальна серед нових варіантів (P-15 vs легасі, не помилка): 1 (legacy_id: 100)',
            $lines,
        );
    }
}
