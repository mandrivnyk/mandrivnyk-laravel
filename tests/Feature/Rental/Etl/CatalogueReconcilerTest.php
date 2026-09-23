<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Models\RentalProduct;
use App\Modules\Rental\Models\RentalProductTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * docs/tasks/E-01-rental-catalogue-etl.md, "Звірка — обовʼязкова частина
 * задачі". Fixture-based, like CatalogueImporterTest — no legacy database.
 */
class CatalogueReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): FakeLegacyCatalogueSource
    {
        return (new FakeLegacyCatalogueSource)
            ->addCategory(1, 0, 'Палатки', true, 'Намети')
            ->addProduct(
                productId: 100, prokatId: 900, categoryId: 1, url: 'tent-a',
                enabled: true,
                prokatName: 'Прокатное название A', productName: 'Базовое название A',
                prokatDescription: 'Опис Ñ diacritics test', productDescription: null,
                productSummary: null, prokatExtraInfo: null,
                depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
                maximumQuantity: 5, bufferDays: 1,
                prices: [1 => 100, 2 => 100], priceNext: 60,
            );
    }

    public function test_reconciliation_passes_after_a_clean_import(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
    }

    public function test_reconciliation_fails_on_a_missing_product(): void
    {
        // Import, then delete a row behind the reconciler's back — like
        // data that silently failed to import.
        (new CatalogueImporter($this->fixture()))->import();
        $product = RentalProduct::where('legacy_id', 100)->firstOrFail();
        $product->tariff()->delete();
        $product->translations()->delete();
        $product->delete();

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('MISMATCH', implode("\n", $report->lines));
    }

    public function test_reconciliation_fails_on_a_diacritic_only_difference(): void
    {
        // The whole reason for LIKE BINARY: the app's own default collation
        // (utf8mb4_uca1400_ai_ci) treats "Ñ" and "N" as equal, so an
        // ordinary `=` comparison would not catch this at all.
        (new CatalogueImporter($this->fixture()))->import();

        $product = RentalProduct::where('legacy_id', 100)->firstOrFail();
        RentalProductTranslation::where('rental_product_id', $product->id)
            ->where('locale', 'ru')
            ->update(['description' => 'Опис N diacritics test']);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
    }
}
