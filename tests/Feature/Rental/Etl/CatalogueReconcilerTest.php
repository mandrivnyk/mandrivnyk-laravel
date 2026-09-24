<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Etl\LegacyCatalogueSource;
use App\Modules\Rental\Etl\ReconciliationReport;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\RentalTariffTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Rental\FakeLegacyCatalogueSource;
use Tests\TestCase;

/**
 * docs/tasks/E-01-rental-catalogue-etl.md, "Звірка — обовʼязкова частина
 * задачі". Fixture-based, like CatalogueImporterTest — no legacy database.
 * Each failure test damages the app side in one way and proves the
 * reconciliation, compared against legacy, notices.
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
                productSummary: str_repeat('Анонс ', 60), prokatExtraInfo: 'Комплектация A',
                depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
                maximumQuantity: 5, bufferDays: 1,
                prices: [1 => 100, 2 => 100], priceNext: 60,
                productPrice: 950.0,
            )
            ->addProduct(
                productId: 101, prokatId: 901, categoryId: null, url: 'tent-b',
                enabled: false,
                prokatName: null, productName: 'Базовое название B',
                prokatDescription: null, productDescription: null,
                productSummary: null, prokatExtraInfo: null,
                depositPrice: 500.0, minimumRentalDaysOverride: 3, weekendMode: 1,
                maximumQuantity: 1, bufferDays: 0,
                prices: [1 => 50], priceNext: 10,
            )
            ->addProductUkText('prokat_name', 100, 'Прокатна назва A')
            ->addProductUkText('summary', 100, str_repeat('Анонс ', 50))
            ->addSku(100, 'ART-A')
            ->addUsedPriceSku(100, 'Намет б/у', 'ART-A', 400.0)
            // E-03: A's canonical link (category 1, sort 2) plus a link
            // into legacy category 5 — never registered via addCategory(),
            // i.e. a store category outside the 75 rental branches — which
            // must be dropped rather than imported.
            ->addCategoryLink(100, 1, 2)
            ->addCategoryLink(100, 5, 3);
    }

    private function importAndReconcile(?callable $damage = null): ReconciliationReport
    {
        (new CatalogueImporter($this->fixture()))->import();
        if ($damage !== null) {
            $damage(CatalogueProduct::where('legacy_id', 100)->firstOrFail());
        }

        return (new CatalogueReconciler($this->fixture()))->run();
    }

    public function test_reconciliation_passes_after_a_clean_import(): void
    {
        $report = $this->importAndReconcile();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
    }

    public function test_verify_command_exits_non_zero_when_a_value_is_truncated(): void
    {
        $this->app->instance(LegacyCatalogueSource::class, $this->fixture());
        (new CatalogueImporter($this->fixture()))->import();
        $this->artisan('rental:catalogue:verify')->assertExitCode(0);

        // A summary cut to 255 characters — the exact loss the first
        // import produced on real data.
        $product = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $translation = CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', 'ru')->firstOrFail();
        $translation->update(['summary' => mb_substr($translation->summary, 0, 255)]);

        $this->artisan('rental:catalogue:verify')->assertExitCode(1);
    }

    public function test_verify_command_exits_non_zero_when_a_price_is_changed(): void
    {
        // E-02: docs/tasks/E-02-rental-prices-etl.md — a price edited only
        // on the app side (never touching legacy) must fail reconciliation.
        $this->app->instance(LegacyCatalogueSource::class, $this->fixture());
        (new CatalogueImporter($this->fixture()))->import();
        $this->artisan('rental:catalogue:verify')->assertExitCode(0);

        $product = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $product->update(['price' => '111.11']);

        $this->artisan('rental:catalogue:verify')->assertExitCode(1);
    }

    /**
     * E-04, docs/tasks/E-04-product-identifiers-etl.md, "Готово, коли":
     * "звірка вміє не зійтися: спотвори один article навмисно й покажи, що
     * вона це бачить і називає товар."
     */
    public function test_reconciliation_fails_and_names_the_product_when_an_article_is_spoiled(): void
    {
        $report = $this->importAndReconcile(function (CatalogueProduct $product) {
            $product->update(['article' => 'SPOILED-BY-TEST']);
        });

        $this->assertFalse($report->ok);
        $lines = implode("\n", $report->lines);
        $this->assertStringContainsString('[MISMATCH] article: значень збігається', $lines);
        $this->assertStringContainsString('розбіжність, legacy_id: 100', $lines);
    }

    /**
     * E-04: two б/в-marked SKUs of the same product carrying different
     * codes must be named in the report by id, not silently dropped —
     * `article` still gets the minimum-priced one's code.
     */
    public function test_reconciliation_reports_products_with_conflicting_used_price_sku_codes(): void
    {
        $source = $this->fixture()
            ->addProduct(
                productId: 200, prokatId: 950, categoryId: 1, url: 'tent-conflict',
                enabled: true,
                prokatName: 'Конфлікт', productName: 'Конфлікт',
                prokatDescription: null, productDescription: null,
                productSummary: null, prokatExtraInfo: null,
                depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
                maximumQuantity: 1, bufferDays: 0,
                prices: [1 => 10], priceNext: 5,
            )
            ->addUsedPriceSku(200, 'Палатка б/в', 'EXPENSIVE', 900.0)
            ->addUsedPriceSku(200, 'Палатка б/в', 'CHEAP', 400.0)
            ->addCategoryLink(200, 1, 4);

        (new CatalogueImporter($source))->import();
        $report = (new CatalogueReconciler($source))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $this->assertSame('CHEAP', CatalogueProduct::where('legacy_id', 200)->value('article'));

        $lines = implode("\n", $report->lines);
        $this->assertStringContainsString('товари з різними кодами серед б/в-артикулів (id): 200 (1)', $lines);
    }

    public function test_reconciliation_fails_on_a_summary_lost_to_null(): void
    {
        $report = $this->importAndReconcile(function (CatalogueProduct $product) {
            CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', 'uk')->update(['summary' => null]);
        });

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] summary, uk', implode("\n", $report->lines));
    }

    public function test_reconciliation_does_not_excuse_a_product_without_a_category(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $product = CatalogueProduct::where('legacy_id', 101)->firstOrFail();
        $product->tariff()->delete();
        $product->translations()->delete();
        $product->delete();

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] catalogue_products (COUNT): legacy=2 app=1', implode("\n", $report->lines));
    }

    public function test_reconciliation_fails_on_a_diacritic_only_difference(): void
    {
        // The whole reason for LIKE BINARY: the app's own default collation
        // (utf8mb4_uca1400_ai_ci) treats "Ñ" and "N" as equal, so an
        // ordinary `=` comparison would not catch this at all.
        $report = $this->importAndReconcile(function (CatalogueProduct $product) {
            CatalogueProductTranslation::where('catalogue_product_id', $product->id)
                ->where('locale', 'ru')
                ->update(['description' => 'Опис N diacritics test']);
        });

        $this->assertFalse($report->ok);
    }

    public function test_reconciliation_fails_on_a_changed_tier_price(): void
    {
        $report = $this->importAndReconcile(function (CatalogueProduct $product) {
            RentalTariffTier::where('tariff_id', $product->tariff->id)->where('day', 2)->update(['price' => 99]);
        });

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] сума price_1..price_14', implode("\n", $report->lines));
    }

    /**
     * `categoryUkNames()` covers all 118 legacy categories, store branches
     * included (E-03) — a clean import must not be flagged just because a
     * store category happens to have a uk_UA name in `mylang`.
     */
    public function test_reconciliation_ignores_uk_names_of_out_of_scope_categories(): void
    {
        $source = $this->fixture()->addOutOfScopeCategoryUkName(999, 'Категорія магазину');

        (new CatalogueImporter($source))->import();
        $report = (new CatalogueReconciler($source))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
    }

    /**
     * E-03, docs/tasks/E-03-rental-catalogue-scope.md, "sort переносимо як
     * є". A pivot row edited only on the app side — never touching
     * legacy — must fail the pair-level check that compares sort too, not
     * just presence.
     */
    public function test_reconciliation_fails_when_a_pivot_sort_is_changed_without_touching_legacy(): void
    {
        $report = $this->importAndReconcile(function (CatalogueProduct $product) {
            DB::table('catalogue_category_product')->where('catalogue_product_id', $product->id)->update(['sort' => 999]);
        });

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] звʼязки товар:категорія (з sort): збігаються', implode("\n", $report->lines));
    }

    /**
     * A pivot row deleted only on the app side (e.g. someone ran `detach()`
     * outside the ETL) must fail both the COUNT and the pair-level check.
     */
    public function test_reconciliation_fails_when_a_pivot_link_is_deleted_without_touching_legacy(): void
    {
        $report = $this->importAndReconcile(function (CatalogueProduct $product) {
            DB::table('catalogue_category_product')->where('catalogue_product_id', $product->id)->delete();
        });

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] catalogue_category_product (COUNT)', implode("\n", $report->lines));
    }

    /**
     * E-03, "Готово, коли": a store category left in `catalogue_categories`
     * (e.g. a prune that never ran, or one this test re-creates after a
     * clean import) must fail both the raw-count check and the explicit
     * "leftover store categories" check.
     */
    public function test_reconciliation_fails_when_a_store_category_was_not_removed(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        // Legacy category 5 is the store category the fixture's product A
        // links into (dropped from the pivot) — never registered via
        // addCategory(), so it must not exist in catalogue_categories either.
        CatalogueCategory::create(['legacy_id' => 5, 'is_active' => true, 'sort' => 0]);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] магазинні категорії, що лишились', implode("\n", $report->lines));
    }

    /**
     * docs/architecture/rental-schema.md, "Інваріант канонічної категорії".
     * Written straight to the database, bypassing `CatalogueProduct::saving()`
     * entirely (`DB::table()`, not the Eloquent model) — the whole point is
     * to prove the *reconciliation* catches this independently of the
     * model-level guard, per the card's explicit demand: spoil one row on
     * purpose and show the check notices.
     */
    public function test_reconciliation_fails_when_the_canonical_invariant_is_broken(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $product = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $otherCategory = CatalogueCategory::create(['legacy_id' => 777, 'is_active' => true, 'sort' => 0]);

        DB::table('catalogue_products')->where('id', $product->id)->update(['catalogue_category_id' => $otherCategory->id]);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] інваріант ADR 0016', implode("\n", $report->lines));
    }

    /**
     * A row with `legacy_id IS NULL` was created by a human, not by this ETL.
     * The import must leave it alone and the reconciliation must report it
     * rather than count it as a discrepancy. On E-03 an unscoped count made
     * one hand-made category read as a failure, and it was deleted to make
     * the number fit — the deletion was the symptom, this check is the cure.
     */
    public function test_reconciliation_reports_rows_outside_the_etl_instead_of_failing(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $handMade = CatalogueCategory::create(['legacy_id' => null, 'is_active' => true, 'sort' => 0]);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertTrue($report->ok);
        $this->assertStringContainsString(
            'рядків поза ETL (legacy_id IS NULL), не звіряються: 1',
            implode("\n", $report->lines),
        );

        // And the import itself does not reach for it either.
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertNotNull(CatalogueCategory::find($handMade->id));
    }
}
