<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Etl\CatalogueReconciler;
use App\Modules\Rental\Etl\LegacyCatalogueSource;
use App\Modules\Rental\Etl\ReconciliationReport;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\RentalTariff;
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
            ->addCategory(1, 0, 'Палатки', true, 'Намети', sortPriceTable: 300)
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
                // P-33, docs/tasks/P-33-product-video.md.
                videoUrl: 'https://youtube.com/watch?v=tent-a',
                // P-45: unpublished in legacy; 101 below is published.
                productStatus: 0,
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

    // The price- and article-spoiling tests that used to live here (E-02,
    // E-04) are gone with the columns and the checks that compared them
    // against legacy (P-15, docs/tasks/P-15-derived-prices.md): article,
    // price and used_price are derived from `catalogue_product_variants` and
    // reconciled there by `VariantReconciler`, not here.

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

    /**
     * P-32 (docs/tasks/P-32-category-urls.md): the category address is the
     * one thing CLAUDE.md's "URL вітрин зберігаються 1:1" rests on, and
     * until this card there was no column for it at all. A slug that drifts
     * from `shop_category.url` must fail the reconciliation the same way a
     * translated name does — byte for byte, not by the app's own
     * diacritic-insensitive collation.
     */
    public function test_reconciliation_fails_on_a_changed_category_slug(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        CatalogueCategory::where('legacy_id', 1)->update(['slug' => 'palatki-changed-by-hand']);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('slug категорії', implode("\n", $report->lines));
    }

    /** P-407: the price-table order is reconciled, a value changed by hand fails the run. */
    public function test_reconciliation_fails_on_a_changed_price_table_order(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $this->assertTrue((new CatalogueReconciler($this->fixture()))->run()->ok);

        CatalogueCategory::where('legacy_id', 1)->update(['price_table_order' => 301]);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] sort_price_table розходиться, legacy category 1', implode("\n", $report->lines));
    }

    /**
     * P-32: an emptied slug is a different failure from a changed one — the
     * count check catches it, and it is the state every category was in
     * before this card.
     */
    public function test_reconciliation_fails_when_a_category_slug_is_emptied(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        CatalogueCategory::where('legacy_id', 1)->update(['slug' => null]);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString(
            '[MISMATCH] catalogue_categories.slug заповнено (COUNT): legacy=1 app=0',
            implode("\n", $report->lines)
        );
    }

    /**
     * P-33 (docs/tasks/P-33-product-video.md): `video_url` gets the same
     * byte-for-byte `LIKE BINARY` treatment as `slug` — a value that drifts
     * from `shop_product.video_url` must fail, not read as merely "different
     * text".
     */
    public function test_reconciliation_fails_on_a_changed_video_url(): void
    {
        $report = $this->importAndReconcile(function (CatalogueProduct $product) {
            $product->update(['video_url' => 'https://youtube.com/watch?v=changed-by-hand']);
        });

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('video_url', implode("\n", $report->lines));
    }

    /**
     * P-33: an emptied video_url is a different failure from a changed one —
     * the count check catches it (same shape as the slug pair above).
     */
    public function test_reconciliation_fails_when_a_video_url_is_emptied(): void
    {
        $report = $this->importAndReconcile(function (CatalogueProduct $product) {
            $product->update(['video_url' => null]);
        });

        $this->assertFalse($report->ok);
        $this->assertStringContainsString(
            '[MISMATCH] video_url заповнено (COUNT): legacy=1 app=0',
            implode("\n", $report->lines)
        );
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

    /**
     * P-44, ADR 0024: a product that is not let out for rent may have no
     * tariff, and the reconciliation must stay green for it.
     */
    public function test_a_non_rentable_product_without_a_tariff_passes_the_reconciliation(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $product = CatalogueProduct::where('legacy_id', 101)->firstOrFail();
        $this->assertFalse($product->is_rentable);
        $product->tariff()->delete();

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
    }

    public function test_a_rentable_product_without_a_tariff_still_fails_the_reconciliation(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        CatalogueProduct::where('legacy_id', 100)->firstOrFail()->tariff()->delete();

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] rental_tariffs (COUNT)', implode("\n", $report->lines));
    }

    /**
     * P-47: the tariff expectation comes from legacy alone. Legacy says
     * product 101 is disabled, so a tariff on it is a discrepancy, exactly
     * like a missing one on an enabled product.
     */
    public function test_a_tariff_on_a_product_disabled_in_legacy_fails_the_reconciliation(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $product = CatalogueProduct::where('legacy_id', 101)->firstOrFail();
        $this->assertNull($product->tariff);
        RentalTariff::create([
            'catalogue_product_id' => $product->id,
            'currency' => 'UAH',
            'price_next' => 0,
            'tier_count' => 14,
        ]);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $text = implode("\n", $report->lines);
        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] тарифи в товарів, вимкнених у легасі (мають бути 0): legacy=0 app=1', $text);
        $this->assertStringContainsString('розбіжність, legacy_id: 101', $text);
    }

    /**
     * P-47: the opposite side. An enabled product that lost its tariff is
     * named by legacy_id, whatever the app says about the product.
     */
    public function test_an_enabled_product_without_a_tariff_is_named_by_legacy_id(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        CatalogueProduct::where('legacy_id', 100)->firstOrFail()->tariff()->delete();

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $text = implode("\n", $report->lines);
        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] увімкнені в легасі без тарифу (мають бути 0): legacy=0 app=1', $text);
        $this->assertStringContainsString('розбіжність, legacy_id: 100', $text);
    }

    public function test_a_tariff_on_a_product_switched_to_non_rentable_does_not_hide_a_count_error(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        // Legacy says product 100 is rentable; the app says it is not.
        CatalogueProduct::where('legacy_id', 100)->update(['is_rentable' => false]);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
    }

    /**
     * P-45, ADR 0024: the publication flag is reconciled against
     * `shop_product.status`, by count and product by product.
     */
    public function test_a_faithful_import_passes_the_publication_checks(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $this->assertStringContainsString('[OK] is_published=0, неопубліковані (COUNT)', implode("\n", $report->lines));
        $this->assertNotNull(CatalogueProduct::where('legacy_id', 100)->where('is_published', false)->first());
    }

    public function test_an_unpublished_product_published_by_hand_fails_the_reconciliation(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        CatalogueProduct::where('legacy_id', 100)->update(['is_published' => true]);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] is_published=0, неопубліковані (COUNT)', implode("\n", $report->lines));
    }

    public function test_swapped_publication_flags_with_equal_totals_still_fail(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        // 100 was unpublished, 101 published: swap, so every total stays equal.
        CatalogueProduct::where('legacy_id', 100)->update(['is_published' => true]);
        CatalogueProduct::where('legacy_id', 101)->update(['is_published' => false]);

        $report = (new CatalogueReconciler($this->fixture()))->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] is_published товару: збігається', implode("\n", $report->lines));
    }
}
