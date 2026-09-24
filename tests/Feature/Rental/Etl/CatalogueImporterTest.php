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
            productPrice: 1000.0,
        );
        $source->addProductUkText('prokat_name', 100, 'Прокатна назва A')
            ->addProductUkText('prokat_description', 100, 'Прокатний опис A');

        // E-02: three SKUs marked "б/у" at different prices — the used
        // price is the minimum (300), not the first match (700) or the
        // last (500). A fourth, unmarked SKU must be ignored entirely.
        // E-04: all three б/в-marked SKUs carry the same code, ART-A —
        // article is taken from the minimum-priced one (300), same as
        // used_price, no conflict.
        $source->addUsedPriceSku(100, 'Намет двомісний б/у', 'ART-A', 700.0)
            ->addUsedPriceSku(100, 'Намет двомісний б.у', 'ART-A', 300.0)
            ->addUsedPriceSku(100, 'Намет двомісний вживаний', 'ART-A', 500.0)
            ->addUsedPriceSku(100, 'Намет двомісний новий', null, 50.0);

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

        // E-04: the full SKU pool `article`'s step-2 fallback reads when a
        // product has no б/в candidate at all — B has two differing codes,
        // C one blank code, D and E none. A's own SKU list here plays no
        // role: its б/в candidates above already decide its article.
        $source->addSku(100, 'ART-A')
            ->addSku(101, 'ART-B1')->addSku(101, 'ART-B2')
            ->addSku(102, '  ');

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

        $tariffD = RentalTariff::where('legacy_id', 903)->firstOrFail();
        $this->assertSame(0, RentalTariffTier::where('tariff_id', $tariffD->id)->count(), 'fully zero tariff still gets a tariff row, just no tiers');
    }

    public function test_products_without_a_legacy_category_are_imported_with_a_null_category(): void
    {
        $summary = (new CatalogueImporter($this->fixture()))->import();

        $productC = CatalogueProduct::where('legacy_id', 102)->firstOrFail();
        $this->assertNull($productC->catalogue_category_id);
        $this->assertSame(5, $summary->productsImported);
    }

    public function test_long_summary_is_imported_in_full(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $productE = CatalogueProduct::where('legacy_id', 104)->firstOrFail();
        $translation = CatalogueProductTranslation::where('catalogue_product_id', $productE->id)->where('locale', 'ru')->firstOrFail();

        $this->assertSame(str_repeat('a', 300), $translation->summary);
    }

    /**
     * E-04, docs/tasks/E-04-product-identifiers-etl.md. Replaces the old
     * "exactly one SKU" rule: A has three б/в-marked SKUs, all sharing
     * ART-A, and the minimum-priced one wins — same selection as
     * used_price. B, C, D, E have no б/в candidate at all, and none of
     * them has a single shared code across every SKU either (B: two
     * different codes; C: one blank; D, E: none) -> null.
     */
    public function test_article_is_taken_from_the_used_price_sku(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $articles = CatalogueProduct::orderBy('legacy_id')->pluck('article', 'legacy_id')->all();

        $this->assertSame(
            [100 => 'ART-A', 101 => null, 102 => null, 103 => null, 104 => null],
            $articles,
        );
    }

    /**
     * E-04: no б/в candidate at all -> falls back to "every SKU of the
     * product carries the same code".
     */
    public function test_article_falls_back_to_a_shared_sku_code_when_no_used_sku_exists(): void
    {
        $source = $this->fixture();
        $source->addProduct(
            productId: 105, prokatId: 905, categoryId: 2, url: 'tent-f',
            enabled: true,
            prokatName: 'F', productName: 'F',
            prokatDescription: null, productDescription: null,
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
            maximumQuantity: 1, bufferDays: 0,
            prices: [1 => 10], priceNext: 5,
        );
        $source->addSku(105, 'SHARED')->addSku(105, 'SHARED')->addSku(105, 'SHARED');

        (new CatalogueImporter($source))->import();

        $productF = CatalogueProduct::where('legacy_id', 105)->firstOrFail();
        $this->assertSame('SHARED', $productF->article);
    }

    /**
     * E-04, "Коли б/в-артикулів кілька": two б/в-marked SKUs carrying
     * different codes -> article gets the code of the minimum-priced one
     * (the same SKU used_price is taken from), not the other.
     */
    public function test_article_takes_the_used_price_skus_code_when_used_skus_disagree(): void
    {
        $source = $this->fixture();
        $source->addProduct(
            productId: 106, prokatId: 906, categoryId: 2, url: 'tent-g',
            enabled: true,
            prokatName: 'G', productName: 'G',
            prokatDescription: null, productDescription: null,
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
            maximumQuantity: 1, bufferDays: 0,
            prices: [1 => 10], priceNext: 5,
        );
        $source->addUsedPriceSku(106, 'Палатка б/в', 'CHEAP', 400.0)
            ->addUsedPriceSku(106, 'Палатка б/в', 'EXPENSIVE', 900.0);

        (new CatalogueImporter($source))->import();

        $productG = CatalogueProduct::where('legacy_id', 106)->firstOrFail();
        $this->assertSame('CHEAP', $productG->article, 'the code of the minimum-priced б/в SKU, same one used_price is taken from');
    }

    /**
     * E-04: a б/в candidate exists (used_price is not null) but its own
     * SKU code is blank — article stays null, it must not fall back to a
     * shared code elsewhere on the product even if one exists.
     */
    public function test_article_stays_null_when_the_used_price_sku_has_no_code(): void
    {
        $source = $this->fixture();
        $source->addProduct(
            productId: 107, prokatId: 907, categoryId: 2, url: 'tent-h',
            enabled: true,
            prokatName: 'H', productName: 'H',
            prokatDescription: null, productDescription: null,
            productSummary: null, prokatExtraInfo: null,
            depositPrice: 0.0, minimumRentalDaysOverride: 0, weekendMode: -1,
            maximumQuantity: 1, bufferDays: 0,
            prices: [1 => 10], priceNext: 5,
        );
        $source->addUsedPriceSku(107, 'Палатка б/в', null, 400.0);
        // Every other SKU of the product shares one code — but that must
        // not matter: a б/в candidate exists, so step 2 never runs.
        $source->addSku(107, 'WOULD-HAVE-MATCHED')->addSku(107, 'WOULD-HAVE-MATCHED');

        (new CatalogueImporter($source))->import();

        $productH = CatalogueProduct::where('legacy_id', 107)->firstOrFail();
        $this->assertNull($productH->article);
    }

    public function test_price_is_taken_from_the_legacy_product_price(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $productA = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $this->assertSame('1000.00', $productA->price);

        $productB = CatalogueProduct::where('legacy_id', 101)->firstOrFail();
        $this->assertNull($productB->price, 'legacy shop_product.price = 0 means unset, same sentinel as deposit_price -> null');
    }

    public function test_used_price_is_the_minimum_among_skus_marked_used(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $productA = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $this->assertSame(
            '300.00',
            $productA->used_price,
            'three б/у-marked SKUs at 700, 300, 500 -> the minimum, 300, not the first or last match',
        );
    }

    public function test_used_price_stays_null_when_no_sku_is_marked_used(): void
    {
        (new CatalogueImporter($this->fixture()))->import();

        $productB = CatalogueProduct::where('legacy_id', 101)->firstOrFail();
        $this->assertNull($productB->used_price, 'no б/у SKU at all -> null, never 0 (0 would mean "free")');
    }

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
            'article' => null,
            'status' => 'enabled',
            'max_quantity' => 1,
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
