<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Enums\WeekendMode;
use App\Modules\Rental\Etl\CatalogueImporter;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Models\RentalTariffTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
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

        $source->addCategory(1, 0, 'Палатки', true, 'Намети', sortPriceTable: 300)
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
            productPrice: 1000.0,
            // P-33, docs/tasks/P-33-product-video.md: a real video_url.
            videoUrl: 'https://youtube.com/watch?v=tent-a',
        );
        $source->addProductUkText('prokat_name', 100, 'Прокатна назва A')
            ->addProductUkText('prokat_description', 100, 'Прокатний опис A');

        // B: prokat_name/description blank -> falls back to base product
        // fields; deposit and override are real, non-sentinel values;
        // weekend_mode explicitly enabled; sparse tariff (days 1-3 only);
        // no Ukrainian text at all anywhere -> no uk translation row.
        // video_url is the empty string here on purpose (P-33: the one
        // measured legacy row shaped exactly like this must import as null,
        // not as a stored empty string).
        $source->addProduct(
            productId: 101, prokatId: 901, categoryId: 2, url: 'tent-b',
            enabled: true,
            prokatName: '', productName: 'Базовое название B',
            prokatDescription: null, productDescription: 'Базовое описание B',
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 500.0, minimumRentalDaysOverride: 3, weekendMode: 1,
            maximumQuantity: 2, bufferDays: 0,
            prices: [1 => 100, 2 => 90, 3 => 80], priceNext: 0,
            videoUrl: '',
        );

        // C: no legacy category — imported with a null category, not invented.
        $source->addProduct(
            productId: 102, prokatId: 902, categoryId: null, url: 'tent-c',
            enabled: true,
            prokatName: 'Прокатное название C', productName: 'Базовое название C',
            prokatDescription: null, productDescription: null,
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: 0,
            maximumQuantity: 1, bufferDays: 0,
            prices: [1 => 50], priceNext: 10,
            // P-45: enabled but not published — the 39-product shape in legacy.
            productStatus: 0,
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

        // E: summary longer than 255 characters — must arrive in full.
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

        // E-03: category links (shop_category_products). A lies in two
        // rental categories (its canonical 2, plus root 1) with legacy sort
        // carried over; A also has a link into category 99, never added via
        // addCategory() above — simulating a store category outside the 75
        // rental branches, which must be dropped. B's only link is its own
        // canonical. C has no canonical (categoryId: null in addProduct
        // above) but still gets a non-canonical link into category 1.
        $source->addCategoryLink(100, 2, 5)
            ->addCategoryLink(100, 1, 1)
            ->addCategoryLink(100, 99, 9)
            ->addCategoryLink(101, 2, 0)
            ->addCategoryLink(102, 1, 4);

        $source->setStoreProductTotal(6)->addStoreOnlyProduct(500, 0);

        return $source;
    }

    /** P-407: `sort_price_table` arrives as `price_table_order`; a source without one leaves it empty. */
    public function test_it_carries_the_price_table_order_of_a_category(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame(300, CatalogueCategory::where('legacy_id', 1)->value('price_table_order'));
        $this->assertNull(CatalogueCategory::where('legacy_id', 2)->value('price_table_order'));
    }

    public function test_it_imports_categories_with_parent_links_and_translations(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $root = CatalogueCategory::where('legacy_id', 1)->firstOrFail();
        $child = CatalogueCategory::where('legacy_id', 2)->firstOrFail();

        $this->assertNull($root->parent_id);
        $this->assertSame($root->id, $child->parent_id);
        $this->assertTrue($root->is_active);

        $this->assertSame('Намети', CatalogueCategoryTranslation::where('catalogue_category_id', $root->id)->where('locale', 'uk')->value('name'));
        $this->assertNull(CatalogueCategoryTranslation::where('catalogue_category_id', $child->id)->where('locale', 'uk')->value('name'));
        $this->assertSame('Двухместные', CatalogueCategoryTranslation::where('catalogue_category_id', $child->id)->where('locale', 'ru')->value('name'));
    }

    public function test_prokat_fields_win_over_base_product_fields_when_filled(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $product = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $ru = CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', 'ru')->firstOrFail();

        $this->assertSame('Прокатное название A', $ru->name);
        $this->assertSame('Прокатное описание A', $ru->description);
        $this->assertSame('Комплектация A', $ru->extra_info);

        $uk = CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', 'uk')->firstOrFail();
        $this->assertSame('Прокатна назва A', $uk->name);
        $this->assertSame('Прокатний опис A', $uk->description);
    }

    public function test_blank_prokat_fields_fall_back_to_base_product_fields(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $product = CatalogueProduct::where('legacy_id', 101)->firstOrFail();
        $ru = CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', 'ru')->firstOrFail();

        $this->assertSame('Базовое название B', $ru->name);
        $this->assertSame('Базовое описание B', $ru->description);

        $this->assertNull(
            CatalogueProductTranslation::where('catalogue_product_id', $product->id)->where('locale', 'uk')->first(),
            'no Ukrainian text at all must mean no uk translation row (ADR 0009)'
        );
    }

    public function test_deposit_and_weekend_mode_sentinels_become_null(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $productA = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $this->assertNull($productA->deposit_amount, 'legacy deposit_price=0 means "inherit" -> null (ADR 0014)');
        $this->assertNull($productA->min_rental_days, 'legacy override=0 means "inherit" -> null');

        $tariffA = RentalTariff::where('legacy_id', 900)->firstOrFail();
        $this->assertNull($tariffA->weekend_mode, 'legacy weekend_mode=-1 means "inherit" -> null');

        $productB = CatalogueProduct::where('legacy_id', 101)->firstOrFail();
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

        // P-46: D is not rented (enabled = 0) — no tariff at all, not an empty one.
        $this->assertSame(0, RentalTariff::where('legacy_id', 903)->count());
    }

    /**
     * P-46, owner decision 2026-10-01: a product that is not rented but is
     * published (the gas canisters) is imported, and has no tariff.
     */
    public function test_a_published_product_that_is_not_rented_is_imported_without_a_tariff(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $product = CatalogueProduct::where('legacy_id', 103)->firstOrFail();
        $this->assertFalse($product->is_rentable);
        $this->assertTrue($product->is_published);
        $this->assertSame(0, RentalTariff::where('catalogue_product_id', $product->id)->count());
        $this->assertSame(0, RentalTariff::whereNull('legacy_id')->count());
    }

    /**
     * P-46: a tariff an earlier run left on a product that is not rented is
     * removed with its tiers; the tariffs of rented products are untouched.
     */
    public function test_an_existing_tariff_of_a_product_that_is_not_rented_is_removed(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $product = CatalogueProduct::where('legacy_id', 103)->firstOrFail();
        $stale = RentalTariff::create([
            'catalogue_product_id' => $product->id,
            'legacy_id' => 903,
            'currency' => 'UAH',
            'price_next' => 0,
            'tier_count' => 14,
        ]);
        RentalTariffTier::create(['tariff_id' => $stale->id, 'day' => 1, 'price' => 10]);
        $rentedTariffs = RentalTariff::count() - 1;

        $summary = (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame(1, $summary->tariffsRemoved);
        $this->assertSame(0, RentalTariff::where('catalogue_product_id', $product->id)->count());
        $this->assertSame(0, RentalTariffTier::where('tariff_id', $stale->id)->count());
        $this->assertSame($rentedTariffs, RentalTariff::count());
    }

    public function test_products_without_a_legacy_category_are_imported_with_a_null_category(): void
    {
        $summary = (new CatalogueImporter($this->fixture()))->import();

        $productC = CatalogueProduct::where('legacy_id', 102)->firstOrFail();
        $this->assertNull($productC->catalogue_category_id);
        $this->assertSame(5, $summary->productsImported);
    }

    /**
     * P-33, docs/tasks/P-33-product-video.md: `video_url` is filled
     * unconditionally from legacy on every run, the same idiom as `slug`,
     * with one exception the card's own measurement forced: a legacy row
     * whose `video_url` is the empty string (not NULL) must not be stored
     * as an empty string — it does not count among the 61 filled rows and
     * must read as null here too (`filled()`, matching `CatalogueImporter`'s
     * own name-field fallback rule).
     */
    public function test_video_url_is_imported_and_a_blank_one_becomes_null(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $productA = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $this->assertSame('https://youtube.com/watch?v=tent-a', $productA->video_url);

        $productB = CatalogueProduct::where('legacy_id', 101)->firstOrFail();
        $this->assertNull($productB->video_url, 'an empty-string legacy video_url must import as null, not as stored empty string');

        $productC = CatalogueProduct::where('legacy_id', 102)->firstOrFail();
        $this->assertNull($productC->video_url, 'a legacy row with no video_url at all stays null');
    }

    /**
     * P-44, ADR 0024: `shop_prokat.enabled` lands one to one in
     * `is_rentable` — the column default (true) must not leak into an import.
     */
    public function test_enabled_maps_to_is_rentable(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertTrue(CatalogueProduct::where('legacy_id', 100)->firstOrFail()->is_rentable);
        $this->assertFalse(CatalogueProduct::where('legacy_id', 103)->firstOrFail()->is_rentable);
    }

    /**
     * P-45, ADR 0024: `shop_product.status` lands one to one in
     * `is_published`, independently of `enabled` — the column default
     * (false) must not leak into an import. Replaces the P-44 test that
     * asserted the opposite ("is_published is left alone").
     */
    public function test_status_maps_to_is_published_independently_of_enabled(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $byLegacyId = fn (int $id) => CatalogueProduct::where('legacy_id', $id)->firstOrFail();

        // 100: enabled, status 1; 102: enabled, status 0; 103: disabled, status 1.
        $this->assertTrue($byLegacyId(100)->is_published);
        $this->assertTrue($byLegacyId(100)->is_rentable);
        $this->assertFalse($byLegacyId(102)->is_published);
        $this->assertTrue($byLegacyId(102)->is_rentable);
        $this->assertTrue($byLegacyId(103)->is_published);
        $this->assertFalse($byLegacyId(103)->is_rentable);
        $this->assertSame(1, CatalogueProduct::where('is_published', false)->count());
    }

    /**
     * P-45: legacy wins on every run — a hand edit of the flag does not
     * survive a re-import, same as every other field the importer owns.
     */
    public function test_reimport_overwrites_is_published_from_legacy_and_changes_nothing_else(): void
    {
        (new CatalogueImporter($this->fixture()))->import();
        $snapshot = fn () => CatalogueProduct::orderBy('legacy_id')->get(['id', 'legacy_id', 'is_published', 'is_rentable'])->toArray();
        $before = $snapshot();

        CatalogueProduct::where('legacy_id', 100)->update(['is_published' => false]);
        CatalogueProduct::where('legacy_id', 102)->update(['is_published' => true]);
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame($before, $snapshot());

        (new CatalogueImporter($this->fixture()))->import();
        $this->assertSame($before, $snapshot(), 'a second identical run must change nothing');
    }

    public function test_a_third_status_value_stops_the_import_instead_of_collapsing_into_a_boolean(): void
    {
        $source = $this->fixture()->addProduct(
            productId: 105, prokatId: 905, categoryId: 2, url: 'tent-f',
            enabled: true,
            prokatName: 'F', productName: 'F',
            prokatDescription: null, productDescription: null,
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: 0,
            maximumQuantity: 1, bufferDays: 0,
            prices: [1 => 10], priceNext: 5,
            productStatus: 2,
        );

        try {
            (new CatalogueImporter($source))->import();
            $this->fail('Expected a RuntimeException for shop_product.status = 2.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('105', $e->getMessage());
        }
        $this->assertSame(0, CatalogueProduct::count(), 'the whole import is one transaction');
    }

    public function test_long_summary_is_imported_in_full(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $productE = CatalogueProduct::where('legacy_id', 104)->firstOrFail();
        $translation = CatalogueProductTranslation::where('catalogue_product_id', $productE->id)->where('locale', 'ru')->firstOrFail();

        $this->assertSame(str_repeat('a', 300), $translation->summary);
    }

    // The old E-04/E-02 article and price tests lived here — the importer
    // no longer computes or writes any of the three (P-15,
    // docs/tasks/P-15-derived-prices.md); the equivalent behaviour now
    // lives on the model and is covered by
    // Tests\Feature\Rental\CatalogueProductDerivedPricesTest.

    public function test_every_imported_model_carries_a_legacy_id(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $this->assertSame(0, CatalogueCategory::whereNull('legacy_id')->count());
        $this->assertSame(0, CatalogueProduct::whereNull('legacy_id')->count());
        $this->assertSame(0, RentalTariff::whereNull('legacy_id')->count());
    }

    public function test_import_is_idempotent(): void
    {
        $importer = new CatalogueImporter($this->fixture());

        $importer->import();
        $countsAfterFirstRun = [
            CatalogueCategory::count(),
            CatalogueCategoryTranslation::count(),
            CatalogueProduct::count(),
            CatalogueProductTranslation::count(),
            RentalTariff::count(),
            RentalTariffTier::count(),
            DB::table('catalogue_category_product')->count(),
        ];
        $productIdsAfterFirstRun = CatalogueProduct::orderBy('id')->pluck('id')->all();
        $pivotAfterFirstRun = DB::table('catalogue_category_product')->orderBy('catalogue_product_id')->orderBy('catalogue_category_id')->get()->toArray();

        // A second run reads the exact same fixture again — a fresh
        // FakeLegacyCatalogueSource, just like a fresh legacy DB read.
        (new CatalogueImporter($this->fixture()))->import();

        $countsAfterSecondRun = [
            CatalogueCategory::count(),
            CatalogueCategoryTranslation::count(),
            CatalogueProduct::count(),
            CatalogueProductTranslation::count(),
            RentalTariff::count(),
            RentalTariffTier::count(),
            DB::table('catalogue_category_product')->count(),
        ];
        $pivotAfterSecondRun = DB::table('catalogue_category_product')->orderBy('catalogue_product_id')->orderBy('catalogue_category_id')->get()->toArray();

        $this->assertSame($countsAfterFirstRun, $countsAfterSecondRun, 'a second import must not create duplicates');
        $this->assertSame($productIdsAfterFirstRun, CatalogueProduct::orderBy('id')->pluck('id')->all(), 'existing rows must be updated in place, not recreated');
        $this->assertEquals($pivotAfterFirstRun, $pivotAfterSecondRun, 'a second import must leave the pivot table byte-for-byte the same, sort included');
    }

    /**
     * E-03, docs/tasks/E-03-rental-catalogue-scope.md, "Зв'язки".
     */
    public function test_category_links_carry_the_legacy_sort_and_include_the_canonical(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $productA = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $categoryRoot = CatalogueCategory::where('legacy_id', 1)->firstOrFail();
        $categoryChild = CatalogueCategory::where('legacy_id', 2)->firstOrFail();

        $links = $productA->categories()->get();
        $this->assertSame(
            [$categoryRoot->id, $categoryChild->id],
            $links->pluck('id')->all(),
            'read in sort order: root (sort 1) then canonical child (sort 5)',
        );
    }

    public function test_category_link_sort_values_are_carried_over_1to1(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $productA = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $categoryRoot = CatalogueCategory::where('legacy_id', 1)->firstOrFail();
        $categoryChild = CatalogueCategory::where('legacy_id', 2)->firstOrFail();

        $sorts = $productA->categories()->get()->pluck('pivot.sort', 'id');
        $this->assertSame(1, $sorts[$categoryRoot->id]);
        $this->assertSame(5, $sorts[$categoryChild->id]);
    }

    public function test_links_into_categories_outside_the_rental_scope_are_dropped(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $productA = CatalogueProduct::where('legacy_id', 100)->firstOrFail();

        // The fixture links product A into legacy category 99, never
        // registered via addCategory() — the stand-in for a store category
        // that `categories()` never returns (E-03: the category scope
        // itself is the filter, there is no separate exclusion list).
        $this->assertSame(0, CatalogueCategory::where('legacy_id', 99)->count());
        $this->assertSame(
            [1, 2],
            $productA->categories()->get()->pluck('legacy_id')->sort()->values()->all(),
            'only the two links into rental categories survive, not the one into category 99',
        );
    }

    public function test_a_product_without_a_canonical_can_still_have_category_links(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        // Product C (legacy_id 102) has no legacy category_id at all, but
        // the fixture still links it into category 1 — that link must
        // survive even though there is no canonical to drive it.
        $productC = CatalogueProduct::where('legacy_id', 102)->firstOrFail();
        $this->assertNull($productC->catalogue_category_id);
        $this->assertSame([1], $productC->categories()->get()->pluck('legacy_id')->all());
    }

    /**
     * The measured legacy case (product 357, docs/tasks/E-03): a valid
     * canonical category with no matching row in `shop_category_products`
     * at all. ADR 0016 still requires the canonical to be a real pivot
     * link, so the importer must create it rather than leave the product
     * canonical-but-unlinked (which the model's `saving` invariant would
     * then reject on the very next save).
     */
    public function test_canonical_gets_a_pivot_row_even_when_legacy_never_recorded_the_link(): void
    {
        $source = new FakeLegacyCatalogueSource;
        $source->addCategory(1, 0, 'Прокат палаток', true);
        $source->addProduct(
            productId: 200, prokatId: 950, categoryId: 1, url: 'no-own-link',
            enabled: true,
            prokatName: 'X', productName: 'X',
            prokatDescription: null, productDescription: null,
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
            maximumQuantity: 1, bufferDays: 0,
            prices: [1 => 10], priceNext: 5,
        );
        // Deliberately no addCategoryLink() call for (200, 1).

        (new CatalogueImporter($source))->import();

        $product = CatalogueProduct::where('legacy_id', 200)->firstOrFail();
        $category = CatalogueCategory::where('legacy_id', 1)->firstOrFail();

        $this->assertSame($category->id, $product->catalogue_category_id);
        $this->assertTrue(
            $product->categories()->where('catalogue_categories.id', $category->id)->exists(),
            'the canonical must be a real pivot row (ADR 0016 invariant), invented by the importer when legacy has none',
        );
    }

    /**
     * E-03, "Готово, коли": store categories left over from a pre-E-03
     * import (E-01 imported all 118) must be deleted once nothing
     * references them.
     */
    public function test_import_removes_an_unreferenced_leftover_store_category(): void
    {
        $stray = CatalogueCategory::create(['legacy_id' => 9999, 'is_active' => true, 'sort' => 0]);

        $summary = (new CatalogueImporter($this->fixture()))->import();

        $this->assertNull(CatalogueCategory::find($stray->id));
        $this->assertSame(1, $summary->categoriesRemoved);
    }

    /**
     * E-03, "Готово, коли": "якщо посилається — зупиняється й звітує, а не
     * видаляє." A category still referenced — by a pivot row here, deliberately
     * simulating a stale pre-fix state the importer's own product pass did not
     * touch — must block the whole import rather than be silently dropped.
     */
    public function test_import_refuses_to_delete_a_store_category_still_referenced_by_the_pivot(): void
    {
        $stray = CatalogueCategory::create(['legacy_id' => 9999, 'is_active' => true, 'sort' => 0]);
        $product = CatalogueProduct::create([
            'catalogue_category_id' => null,
            'slug' => 'stray-ref',
            'is_rentable' => true,
            'servicing_days' => 0,
        ]);
        DB::table('catalogue_category_product')->insert([
            'catalogue_product_id' => $product->id,
            'catalogue_category_id' => $stray->id,
            'sort' => 0,
        ]);

        try {
            (new CatalogueImporter($this->fixture()))->import();
            $this->fail('Expected a RuntimeException: the store category is still referenced.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('9999', $e->getMessage());
        }

        $this->assertNotNull(CatalogueCategory::find($stray->id), 'a still-referenced store category must survive the aborted import');
    }
}
