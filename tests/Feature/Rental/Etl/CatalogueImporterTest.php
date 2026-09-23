<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Enums\WeekendMode;
use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Models\RentalCategory;
use App\Modules\Rental\Models\RentalCategoryTranslation;
use App\Modules\Rental\Models\RentalProduct;
use App\Modules\Rental\Models\RentalProductTranslation;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Models\RentalTariffTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * docs/tasks/E-01-rental-catalogue-etl.md. Exercises the transformation
 * rules against fixtures — no connection to the real legacy database
 * (CLAUDE.md: "Тести не ходять у легасі-базу").
 */
class CatalogueImporterTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): FakeLegacyCatalogueSource
    {
        $source = new FakeLegacyCatalogueSource;

        $source->addCategory(1, 0, 'Палатки', true, 'Намети')
            ->addCategory(2, 1, 'Двухместные', true); // no uk translation on purpose

        // A: prokat_name/description win over the base product fields;
        // full 14-tier tariff; deposit sentinel 0 -> null; weekend sentinel
        // -1 -> null; override sentinel 0 -> null; has a uk translation.
        $source->addProduct(
            productId: 100, prokatId: 900, categoryId: 2, url: 'tent-a',
            enabled: true,
            prokatName: 'Прокатное название A', productName: 'Базовое название A',
            prokatDescription: 'Прокатное описание A', productDescription: 'Базовое описание A',
            productSummary: 'Анонс A', prokatExtraInfo: 'Комплектация A',
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
            maximumQuantity: 5, bufferDays: 1,
            prices: array_fill_keys(range(1, 14), 100), priceNext: 60,
        );
        $source->addProductUkText('prokat_name', 100, 'Прокатна назва A')
            ->addProductUkText('prokat_description', 100, 'Прокатний опис A');

        // B: prokat_name/description blank -> falls back to base product
        // fields; deposit and override are real, non-sentinel values;
        // weekend_mode explicitly enabled; sparse tariff (days 1-3 only);
        // no Ukrainian text at all anywhere -> no uk translation row.
        $source->addProduct(
            productId: 101, prokatId: 901, categoryId: 2, url: 'tent-b',
            enabled: true,
            prokatName: '', productName: 'Базовое название B',
            prokatDescription: null, productDescription: 'Базовое описание B',
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 500.0, minimumRentalDaysOverride: 3, weekendMode: 1,
            maximumQuantity: 2, bufferDays: 0,
            prices: [1 => 100, 2 => 90, 3 => 80], priceNext: 0,
        );

        // C: no legacy category — must be skipped, not invented.
        $source->addProduct(
            productId: 102, prokatId: 902, categoryId: null, url: 'tent-c',
            enabled: true,
            prokatName: 'Прокатное название C', productName: 'Базовое название C',
            prokatDescription: null, productDescription: null,
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: 0,
            maximumQuantity: 1, bufferDays: 0,
            prices: [1 => 50], priceNext: 10,
        );

        // D: fully zero tariff, disabled weekend mode, still imported with
        // a tariff row but zero tiers.
        $source->addProduct(
            productId: 103, prokatId: 903, categoryId: 2, url: 'tent-d',
            enabled: false,
            prokatName: 'Прокатное название D', productName: 'Базовое название D',
            prokatDescription: null, productDescription: null,
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: 0,
            maximumQuantity: 0, bufferDays: 0,
            prices: [], priceNext: 0,
        );

        // E: summary longer than the varchar(255) column — must not crash
        // the import, must be dropped (null) rather than truncated.
        $source->addProduct(
            productId: 104, prokatId: 904, categoryId: 2, url: 'tent-e',
            enabled: true,
            prokatName: 'Прокатное название E', productName: 'Базовое название E',
            prokatDescription: null, productDescription: null,
            productSummary: str_repeat('a', 300), prokatExtraInfo: null,
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
            maximumQuantity: 1, bufferDays: 0,
            prices: [1 => 10], priceNext: 5,
        );

        $source->setStoreProductTotal(6)->addStoreOnlyProduct(500, 0);

        return $source;
    }

    public function test_it_imports_categories_with_parent_links_and_translations(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $root = RentalCategory::where('legacy_id', 1)->firstOrFail();
        $child = RentalCategory::where('legacy_id', 2)->firstOrFail();

        $this->assertNull($root->parent_id);
        $this->assertSame($root->id, $child->parent_id);
        $this->assertTrue($root->is_active);

        $this->assertSame('Намети', RentalCategoryTranslation::where('rental_category_id', $root->id)->where('locale', 'uk')->value('name'));
        $this->assertNull(RentalCategoryTranslation::where('rental_category_id', $child->id)->where('locale', 'uk')->value('name'));
        $this->assertSame('Двухместные', RentalCategoryTranslation::where('rental_category_id', $child->id)->where('locale', 'ru')->value('name'));
    }

    public function test_prokat_fields_win_over_base_product_fields_when_filled(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $product = RentalProduct::where('legacy_id', 100)->firstOrFail();
        $ru = RentalProductTranslation::where('rental_product_id', $product->id)->where('locale', 'ru')->firstOrFail();

        $this->assertSame('Прокатное название A', $ru->name);
        $this->assertSame('Прокатное описание A', $ru->description);
        $this->assertSame('Комплектация A', $ru->extra_info);

        $uk = RentalProductTranslation::where('rental_product_id', $product->id)->where('locale', 'uk')->firstOrFail();
        $this->assertSame('Прокатна назва A', $uk->name);
        $this->assertSame('Прокатний опис A', $uk->description);
    }

    public function test_blank_prokat_fields_fall_back_to_base_product_fields(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $product = RentalProduct::where('legacy_id', 101)->firstOrFail();
        $ru = RentalProductTranslation::where('rental_product_id', $product->id)->where('locale', 'ru')->firstOrFail();

        $this->assertSame('Базовое название B', $ru->name);
        $this->assertSame('Базовое описание B', $ru->description);

        $this->assertNull(
            RentalProductTranslation::where('rental_product_id', $product->id)->where('locale', 'uk')->first(),
            'no Ukrainian text at all must mean no uk translation row (ADR 0009)'
        );
    }

    public function test_deposit_and_weekend_mode_sentinels_become_null(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $productA = RentalProduct::where('legacy_id', 100)->firstOrFail();
        $this->assertNull($productA->deposit_amount, 'legacy deposit_price=0 means "inherit" -> null (ADR 0014)');
        $this->assertNull($productA->min_rental_days, 'legacy override=0 means "inherit" -> null');

        $tariffA = RentalTariff::where('legacy_id', 900)->firstOrFail();
        $this->assertNull($tariffA->weekend_mode, 'legacy weekend_mode=-1 means "inherit" -> null');

        $productB = RentalProduct::where('legacy_id', 101)->firstOrFail();
        $this->assertSame('500.00', $productB->deposit_amount);
        $this->assertSame(3, $productB->min_rental_days);

        $tariffB = RentalTariff::where('legacy_id', 901)->firstOrFail();
        $this->assertSame(WeekendMode::Enabled, $tariffB->weekend_mode);
    }

    public function test_tariff_tiers_are_stored_sparsely(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $tariffA = RentalTariff::where('legacy_id', 900)->firstOrFail();
        $this->assertSame(14, RentalTariffTier::where('tariff_id', $tariffA->id)->count());

        $tariffB = RentalTariff::where('legacy_id', 901)->firstOrFail();
        $this->assertSame(3, RentalTariffTier::where('tariff_id', $tariffB->id)->count());
        $this->assertSame('0.00', $tariffB->price_next);

        $tariffD = RentalTariff::where('legacy_id', 903)->firstOrFail();
        $this->assertSame(0, RentalTariffTier::where('tariff_id', $tariffD->id)->count(), 'fully zero tariff still gets a tariff row, just no tiers');
    }

    public function test_products_without_a_legacy_category_are_skipped_not_guessed(): void
    {
        $summary = (new CatalogueImporter($this->fixture()))->import();

        $this->assertNull(RentalProduct::where('legacy_id', 102)->first());
        $this->assertArrayHasKey(102, $summary->productsSkipped);
        $this->assertSame(4, $summary->productsImported, 'only 4 of the 5 fixture products have a category');
    }

    public function test_summary_too_long_for_the_column_is_dropped_not_truncated(): void
    {
        $summary = (new CatalogueImporter($this->fixture()))->import();

        $productE = RentalProduct::where('legacy_id', 104)->firstOrFail();
        $translation = RentalProductTranslation::where('rental_product_id', $productE->id)->where('locale', 'ru')->firstOrFail();

        $this->assertNull($translation->summary);
        $this->assertContains('104:ru', $summary->summaryTooLong);
    }

    public function test_every_imported_model_carries_a_legacy_id(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame(0, RentalCategory::whereNull('legacy_id')->count());
        $this->assertSame(0, RentalProduct::whereNull('legacy_id')->count());
        $this->assertSame(0, RentalTariff::whereNull('legacy_id')->count());
    }

    public function test_import_is_idempotent(): void
    {
        $importer = new CatalogueImporter($this->fixture());

        $importer->import();
        $countsAfterFirstRun = [
            RentalCategory::count(),
            RentalCategoryTranslation::count(),
            RentalProduct::count(),
            RentalProductTranslation::count(),
            RentalTariff::count(),
            RentalTariffTier::count(),
        ];
        $productIdsAfterFirstRun = RentalProduct::orderBy('id')->pluck('id')->all();

        // A second run reads the exact same fixture again — a fresh
        // FakeLegacyCatalogueSource, just like a fresh legacy DB read.
        (new CatalogueImporter($this->fixture()))->import();

        $countsAfterSecondRun = [
            RentalCategory::count(),
            RentalCategoryTranslation::count(),
            RentalProduct::count(),
            RentalProductTranslation::count(),
            RentalTariff::count(),
            RentalTariffTier::count(),
        ];

        $this->assertSame($countsAfterFirstRun, $countsAfterSecondRun, 'a second import must not create duplicates');
        $this->assertSame($productIdsAfterFirstRun, RentalProduct::orderBy('id')->pluck('id')->all(), 'existing rows must be updated in place, not recreated');
    }
}
