<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\LegacyCatalogueSource;
use App\Modules\Rental\Etl\LegacyCategoryFieldsSource;
use App\Modules\Rental\Etl\LegacyCategoryImageSource;
use App\Modules\Rental\Etl\LegacyFeatureSource;
use App\Modules\Rental\Etl\LegacyImageSource;
use App\Modules\Rental\Etl\LegacyTagSource;
use App\Modules\Rental\Etl\LegacyVariantSource;
use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\Support\Rental\FakeLegacyCategoryFieldsSource;
use Tests\Support\Rental\FakeLegacyCategoryImageSource;
use Tests\Support\Rental\FakeLegacyFeatureSource;
use Tests\Support\Rental\FakeLegacyImageSource;
use Tests\Support\Rental\FakeLegacyTagSource;
use Tests\Support\Rental\FakeLegacyVariantSource;
use Tests\TestCase;

/**
 * docs/tasks/P-30-verify-all.md, "Готово, коли": "якщо одна звірка падає,
 * команда падає теж, а дві інші все одно відзвітували — доведи тестом, а
 * не описом." Fixture-based, like the individual reconciler tests — no
 * legacy database (CLAUDE.md: "Тести не ходять у легасі-базу").
 *
 * The image reconciliation is left at its cheapest passing shape
 * (`FakeLegacyImageSource` with zero rows and no import): with no legacy
 * image rows and no `catalogue_images` rows, `ImageReconciler::run()`
 * compares 0 against 0 throughout — see `ImageReconciler::checkCoverage()`,
 * whose "товарів без жодного рядка в легасі" branch treats that as
 * expected, not a mismatch. This test only needs three reconciliations that
 * can independently pass or fail, not a realistic image fixture.
 */
class RentalCatalogueVerifyAllCommandTest extends TestCase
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
                productSummary: str_repeat('Анонс ', 60), prokatExtraInfo: 'Комплектация A',
                depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
                maximumQuantity: 5, bufferDays: 1,
                prices: [1 => 100, 2 => 100], priceNext: 60,
                productPrice: 950.0,
            )
            ->addProductUkText('prokat_name', 100, 'Прокатна назва A')
            ->addProductUkText('summary', 100, str_repeat('Анонс ', 50))
            ->addCategoryLink(100, 1, 2);
    }

    private function variantFixture(): FakeLegacyVariantSource
    {
        Location::firstOrCreate(['code' => 'shop'], ['name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        Location::firstOrCreate(['code' => 'storage'], ['name' => 'Склад', 'role' => LocationRole::Storage, 'address' => '', 'is_active' => true]);

        $source = new FakeLegacyVariantSource;
        $source->addVariant(id: 1000, productId: 100, name: 'Стан: б/в', sku: 'ART-1000', barcode: null, price: 3500.0, available: true, sort: 0);
        $source->addVariant(id: 1001, productId: 100, name: 'Стан: новий', sku: 'ART-1001', barcode: null, price: 5420.0, available: true, sort: 1);
        $source->addSupplier(1, 'own', 'Власний склад', true);

        return $source;
    }

    private function bindPassingSources(): void
    {
        $catalogue = $this->catalogueFixture();
        $this->app->instance(LegacyCatalogueSource::class, $catalogue);
        (new CatalogueImporter($catalogue))->import();

        $variants = $this->variantFixture();
        $this->app->instance(LegacyVariantSource::class, $variants);
        (new VariantImporter($variants))->import();

        $this->app->instance(LegacyImageSource::class, new FakeLegacyImageSource);
        $this->app->instance(LegacyCategoryImageSource::class, new FakeLegacyCategoryImageSource);
        // P-90: the one fixture category has no fields and none are imported.
        $this->app->instance(LegacyCategoryFieldsSource::class, (new FakeLegacyCategoryFieldsSource)->addCategory(1));
        // P-89: no legacy characteristics and none imported — 0 against 0.
        $this->app->instance(LegacyFeatureSource::class, new FakeLegacyFeatureSource);
        // P-92: no legacy tags and none imported — 0 against 0.
        $this->app->instance(LegacyTagSource::class, new FakeLegacyTagSource);
    }

    public function test_command_exits_zero_when_all_three_reconciliations_match(): void
    {
        $this->bindPassingSources();

        $this->artisan('rental:catalogue:verify-all')
            ->expectsOutputToContain('== rental:catalogue:verify ==')
            ->expectsOutputToContain('== rental:catalogue:variants:verify ==')
            ->expectsOutputToContain('== rental:catalogue:images:verify ==')
            ->expectsOutputToContain('== rental:catalogue:category-images:verify ==')
            ->expectsOutputToContain('== rental:catalogue:category-fields:verify ==')
            ->expectsOutputToContain('[OK] rental:catalogue:category-fields:verify')
            ->expectsOutputToContain('== rental:catalogue:features:verify ==')
            ->expectsOutputToContain('[OK] rental:catalogue:features:verify')
            ->expectsOutputToContain('== rental:catalogue:tags:verify ==')
            ->expectsOutputToContain('[OK] rental:catalogue:tags:verify')
            ->expectsOutputToContain('[OK] rental:catalogue:category-images:verify')
            ->expectsOutputToContain('[OK] rental:catalogue:verify')
            ->expectsOutputToContain('[OK] rental:catalogue:variants:verify')
            ->expectsOutputToContain('[OK] rental:catalogue:images:verify')
            ->assertExitCode(0);
    }

    /**
     * The load-bearing case: break only the variants reconciliation (delete
     * one imported variant, same damage `VariantReconcilerTest` uses) and
     * show that the command (a) still prints the catalogue and image
     * sections — both ran, not just the first one — (b) names the failing
     * reconciliation and the failing legacy_id inside its section, and
     * (c) exits non-zero.
     */
    public function test_command_fails_and_still_reports_every_step_when_one_reconciliation_breaks(): void
    {
        $this->bindPassingSources();

        CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail()->delete();

        $this->artisan('rental:catalogue:verify-all')
            ->expectsOutputToContain('== rental:catalogue:verify ==')
            ->expectsOutputToContain('[OK] rental:catalogue:verify')
            ->expectsOutputToContain('== rental:catalogue:variants:verify ==')
            // A single, specific substring rather than two overlapping ones
            // ('legacy_id' and '1000' separately): Laravel's
            // expectsOutputToContain mocks each doWrite() call against the
            // *first eligible* registered expectation (Mockery has no
            // "ordered, non-overlapping" matching here), so two
            // expectations that both match the same five lines — every
            // "розбіжність, legacy_id: 1000" line matches both 'legacy_id'
            // and '1000' — let the first-registered one swallow every call,
            // and the second never gets satisfied even though the text is
            // right there in the real output. One combined substring avoids
            // relying on that ordering.
            ->expectsOutputToContain('розбіжність, legacy_id: 1000')
            ->expectsOutputToContain('== rental:catalogue:images:verify ==')
            ->expectsOutputToContain('[OK] rental:catalogue:images:verify')
            ->expectsOutputToContain('[MISMATCH] rental:catalogue:variants:verify')
            ->assertExitCode(1);
    }

    /**
     * P-51: the category pictures are one of the steps, so a mismatch there
     * alone turns the whole command red (an image row legacy knows nothing of).
     */
    public function test_command_fails_when_only_the_category_images_reconciliation_breaks(): void
    {
        $this->bindPassingSources();

        $category = CatalogueCategory::firstOrFail();
        CatalogueCategoryImage::create([
            'catalogue_category_id' => $category->id, 'path' => 'x.jpg', 'original_filename' => 'x.jpg', 'ext' => 'jpg', 'legacy_id' => 1,
        ]);

        $this->artisan('rental:catalogue:verify-all')
            ->expectsOutputToContain('[OK] rental:catalogue:images:verify')
            ->expectsOutputToContain('[MISMATCH] rental:catalogue:category-images:verify')
            ->assertExitCode(1);
    }
}
