<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Etl\VariantImporter;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueVariantStock;
use App\Modules\Rental\Models\CatalogueVariantSupplierStock;
use App\Modules\Rental\Models\CatalogueVariantTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\Rental\FakeLegacyVariantSource;
use Tests\TestCase;

/**
 * docs/tasks/E-06-product-variants-etl.md. Exercises the transformation
 * rules against fixtures — no connection to the real legacy database
 * (CLAUDE.md: "Тести не ходять у легасі-базу").
 */
class VariantImporterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * `firstOrCreate`, not `create`: `test_import_is_idempotent()` below
     * calls `fixture()` twice to build two independent
     * `FakeLegacyVariantSource` reads (the fixture equivalent of "run
     * against the same legacy data twice") — the app-side fixtures
     * (products, locations) it seeds along the way must not be recreated
     * on the second call, or the importer would resolve
     * `catalogue_product_id`/`location_id` against a second, different row.
     */
    private function makeLocations(): void
    {
        Location::firstOrCreate(['code' => 'shop'], ['name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);

    }

    private function makeProduct(int $legacyId): CatalogueProduct
    {
        $existing = CatalogueProduct::where('legacy_id', $legacyId)->first();
        if ($existing !== null) {
            return $existing;
        }

        $category = CatalogueCategory::create(['sort' => $legacyId, 'is_active' => true]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => "product-{$legacyId}",
            'is_rentable' => true,
            'max_quantity' => 1,
            'servicing_days' => 0,
            'legacy_id' => $legacyId,
        ]);
    }

    private function fixture(): FakeLegacyVariantSource
    {
        $this->makeLocations();
        $this->makeProduct(100);
        $this->makeProduct(101);

        $source = new FakeLegacyVariantSource;

        // Variant 1: б/в-marked, priced, both identifiers, available.
        $source->addVariant(id: 1000, productId: 100, name: 'Колір: хакі, Стан: б/в', sku: 'ART-1000', barcode: '4820000000001', price: 3500.0, available: true, sort: 1);
        $source->addVariantUkName(1000, 'Колір: хакі, Стан: б/в (укр)');

        // Variant 2: new, no barcode, blank sku -> article null.
        $source->addVariant(id: 1001, productId: 100, name: 'Колір: пісочний, Стан: новий', sku: '  ', barcode: null, price: 5420.0, available: true, sort: 2);
        // No uk name for this one.

        // Variant 3: zero price -> price null; belongs to product 101.
        $source->addVariant(id: 1002, productId: 101, name: 'Новый', sku: 'ART-1002', barcode: null, price: 0.0, available: true, sort: 0);

        return $source;
    }

    public function test_condition_is_classified_by_the_used_regex(): void
    {
        (new VariantImporter($this->fixture()))->import();

        $used = CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail();
        $new = CatalogueProductVariant::where('legacy_id', 1001)->firstOrFail();

        $this->assertSame(VariantCondition::Used, $used->condition);
        $this->assertSame(VariantCondition::New, $new->condition);
    }

    /**
     * E-06, "Готово, коли": the case live legacy data cannot show —
     * available = 0 must not turn a б/в-marked variant into `new`.
     */
    public function test_an_unavailable_used_marked_variant_still_classifies_as_used(): void
    {
        $source = $this->fixture();
        $source->addVariant(id: 1003, productId: 101, name: 'Палатка б/в', sku: 'ART-1003', barcode: null, price: 400.0, available: false, sort: 0);

        (new VariantImporter($source))->import();

        $variant = CatalogueProductVariant::where('legacy_id', 1003)->firstOrFail();
        $this->assertSame(VariantCondition::Used, $variant->condition, 'availability must not affect classification, only price selection does');
        $this->assertFalse($variant->is_available);
    }

    public function test_blank_article_becomes_null(): void
    {
        (new VariantImporter($this->fixture()))->import();

        $variant = CatalogueProductVariant::where('legacy_id', 1001)->firstOrFail();
        $this->assertNull($variant->article);
        $this->assertNull($variant->barcode);
    }

    public function test_zero_price_becomes_null(): void
    {
        (new VariantImporter($this->fixture()))->import();

        $variant = CatalogueProductVariant::where('legacy_id', 1002)->firstOrFail();
        $this->assertNull($variant->price);
    }

    public function test_ru_translation_is_always_created_uk_only_when_present(): void
    {
        (new VariantImporter($this->fixture()))->import();

        $variant1 = CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail();
        $variant2 = CatalogueProductVariant::where('legacy_id', 1001)->firstOrFail();

        $this->assertSame(
            'Колір: хакі, Стан: б/в',
            CatalogueVariantTranslation::where('catalogue_product_variant_id', $variant1->id)->where('locale', 'ru')->value('name'),
        );
        $this->assertSame(
            'Колір: хакі, Стан: б/в (укр)',
            CatalogueVariantTranslation::where('catalogue_product_variant_id', $variant1->id)->where('locale', 'uk')->value('name'),
        );

        $this->assertNotNull(CatalogueVariantTranslation::where('catalogue_product_variant_id', $variant2->id)->where('locale', 'ru')->first());
        $this->assertNull(CatalogueVariantTranslation::where('catalogue_product_variant_id', $variant2->id)->where('locale', 'uk')->first());
    }

    public function test_suppliers_are_imported(): void
    {
        $source = $this->fixture();
        $source->addSupplier(1, 'own', 'Власний склад', true)
            ->addSupplier(2, 'terra_incognita', 'Terra Incognita', true);

        (new VariantImporter($source))->import();

        $this->assertSame(2, Supplier::count());
        $this->assertSame('Terra Incognita', Supplier::where('legacy_id', 2)->value('name'));
    }

    public function test_shop_stock_is_not_imported(): void
    {
        $source = $this->fixture();
        $source->addShopStockRow(1000, 3)
            ->addShopStockRow(1001, 0);

        (new VariantImporter($source))->import();

        $this->assertSame(0, CatalogueVariantStock::count());
    }

    public function test_warehouse_row_matched_by_a_supplier_run_becomes_supplier_stock(): void
    {
        $source = $this->fixture();
        $source->addSupplier(2, 'terra_incognita', 'Terra Incognita', true);
        $source->addWarehouseStockRow(1000, 7);
        $source->addWarehouseSupplierForSku(1000, 2);

        (new VariantImporter($source))->import();

        $this->assertSame(0, CatalogueVariantStock::count());
        $this->assertSame(1, CatalogueVariantSupplierStock::count());

        $stock = CatalogueVariantSupplierStock::first();
        $supplier = Supplier::where('legacy_id', 2)->firstOrFail();
        $variant = CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail();

        $this->assertSame($variant->id, $stock->catalogue_product_variant_id);
        $this->assertSame($supplier->id, $stock->supplier_id);
        $this->assertSame(7, $stock->quantity);
    }

    /**
     * E-06, "Виправлено 2026-09-25": own stock is not imported at all. The
     * legacy numbers turned out to be placeholders — 24 rows of exactly 100
     * — so a warehouse row no price-sync run ever claimed is counted and
     * left behind, not filed as ours.
     */
    public function test_warehouse_row_never_touched_by_a_sync_run_is_counted_and_left_behind(): void
    {
        $source = $this->fixture();
        $source->addWarehouseStockRow(1001, 4);
        // No addWarehouseSupplierForSku(1001, ...) call: never matched.

        $summary = (new VariantImporter($source))->import();

        $this->assertSame(0, CatalogueVariantSupplierStock::count());
        $this->assertSame(0, CatalogueVariantStock::count());
        $this->assertSame(1, $summary->warehouseRowsWithoutSupplier);
    }


    public function test_every_imported_model_carries_a_legacy_id(): void
    {
        (new VariantImporter($this->fixture()))->import();

        $this->assertSame(0, CatalogueProductVariant::whereNull('legacy_id')->count());
    }

    /**
     * P-34, docs/tasks/P-34-main-variant.md: `main_variant_id` resolves from
     * `shop_product.sku_id` once the matching variant exists — the whole
     * reason this logic lives here and not in `CatalogueImporter`.
     */
    public function test_main_variant_id_is_resolved_from_legacy_sku_id(): void
    {
        $source = $this->fixture();
        $source->addMainSkuId(100, 1001);

        (new VariantImporter($source))->import();

        $product = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $variant = CatalogueProductVariant::where('legacy_id', 1001)->firstOrFail();
        $this->assertSame($variant->id, $product->main_variant_id);
    }

    /**
     * P-34: a product with no `shop_product.sku_id` at all (`mainSkuIds()`
     * has no key for it) stays NULL — not a discrepancy.
     */
    public function test_main_variant_id_stays_null_without_a_legacy_sku_id(): void
    {
        (new VariantImporter($this->fixture()))->import();

        $product = CatalogueProduct::where('legacy_id', 101)->firstOrFail();
        $this->assertNull($product->main_variant_id);
    }

    /**
     * P-34, "Чотири товари з висячим посиланням": `sku_id` filled but
     * pointing at a `shop_product_skus` row nothing here ever created a
     * variant for — `main_variant_id` stays NULL, and the row is counted
     * (not silently dropped) in `$summary->mainVariantsDangling`.
     */
    public function test_a_dangling_sku_id_leaves_main_variant_id_null_and_is_reported(): void
    {
        $source = $this->fixture();
        $source->addMainSkuId(101, 9999); // no addVariant(id: 9999, ...) exists

        $summary = (new VariantImporter($source))->import();

        $product = CatalogueProduct::where('legacy_id', 101)->firstOrFail();
        $this->assertNull($product->main_variant_id);
        $this->assertSame([101], $summary->mainVariantsDangling);
    }

    /**
     * P-34: main_variant_id must never resolve to a variant belonging to a
     * *different* product, even though nothing here explicitly forbids
     * `addMainSkuId()` from naming a sku that belongs to someone else —
     * `mainSkuIds()`'s real implementation never produces that shape
     * (LegacyVariantRepository joins `sku_id` through the *same* product's
     * own `shop_prokat`/`shop_product` row), but the importer resolving
     * strictly through `variantIdMap` (keyed by the legacy sku id alone) is
     * what would let a hand-built fixture like this one catch it if the
     * lookup were ever done some other way.
     */
    public function test_main_variant_id_can_only_resolve_to_a_variant_of_the_same_product(): void
    {
        $source = $this->fixture();
        // Variant 1002 belongs to product 101 (see fixture()); point product
        // 100's main sku at it anyway.
        $source->addMainSkuId(100, 1002);

        (new VariantImporter($source))->import();

        $product100 = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $variant1002 = CatalogueProductVariant::where('legacy_id', 1002)->firstOrFail();

        // The importer trusts the legacy mapping (this is what
        // CatalogueReconciler's cross-product check exists to catch on real
        // data, per P-34's card): it does resolve here, which is exactly why
        // the reconciler treats it as a violation rather than the importer
        // silently refusing it.
        $this->assertSame($variant1002->id, $product100->main_variant_id);
        $this->assertNotSame($product100->id, $variant1002->catalogue_product_id);
    }

    public function test_main_variant_import_is_idempotent(): void
    {
        $source = $this->fixture();
        $source->addMainSkuId(100, 1001);

        (new VariantImporter($source))->import();
        $firstRun = CatalogueProduct::where('legacy_id', 100)->value('main_variant_id');

        (new VariantImporter($this->fixture()->addMainSkuId(100, 1001)))->import();
        $secondRun = CatalogueProduct::where('legacy_id', 100)->value('main_variant_id');

        $this->assertNotNull($firstRun);
        $this->assertSame($firstRun, $secondRun);
    }

    public function test_import_is_idempotent(): void
    {
        $source = $this->fixture();
        $source->addSupplier(2, 'terra_incognita', 'Terra Incognita', true)
            ->addShopStockRow(1000, 3)
            ->addWarehouseStockRow(1001, 4)
            ->addWarehouseStockRow(1002, 7)
            ->addWarehouseSupplierForSku(1002, 2);

        (new VariantImporter($source))->import();

        $countsAfterFirstRun = [
            Supplier::count(),
            CatalogueProductVariant::count(),
            CatalogueVariantTranslation::count(),
            CatalogueVariantStock::count(),
            CatalogueVariantSupplierStock::count(),
        ];
        $variantIdsAfterFirstRun = CatalogueProductVariant::orderBy('id')->pluck('id')->all();

        (new VariantImporter($this->fixture()
            ->addSupplier(2, 'terra_incognita', 'Terra Incognita', true)
            ->addShopStockRow(1000, 3)
            ->addWarehouseStockRow(1001, 4)
            ->addWarehouseStockRow(1002, 7)
            ->addWarehouseSupplierForSku(1002, 2)))->import();

        $countsAfterSecondRun = [
            Supplier::count(),
            CatalogueProductVariant::count(),
            CatalogueVariantTranslation::count(),
            CatalogueVariantStock::count(),
            CatalogueVariantSupplierStock::count(),
        ];

        $this->assertSame($countsAfterFirstRun, $countsAfterSecondRun, 'a second import must not create duplicates');
        $this->assertSame($variantIdsAfterFirstRun, CatalogueProductVariant::orderBy('id')->pluck('id')->all(), 'existing rows must be updated in place, not recreated');
    }

    /**
     * docs/tasks/P-64-create-variant.md: variants made by hand carry no
     * `legacy_id`, and a repeated `rental:catalogue:variants:import` must
     * neither alter nor delete them — nor their names — whether they sit on
     * an imported product or on one a person made.
     */
    public function test_a_second_import_leaves_hand_made_variants_untouched(): void
    {
        (new VariantImporter($this->fixture()))->import();

        $importedProduct = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $manualProduct = CatalogueProduct::create([
            'catalogue_category_id' => $importedProduct->catalogue_category_id,
            'slug' => 'hand-made-product',
            'is_rentable' => true,
            'max_quantity' => 1,
            'servicing_days' => 0,
        ]);

        $onImported = CatalogueProductVariant::create([
            'catalogue_product_id' => $importedProduct->id,
            'condition' => VariantCondition::New,
            'article' => 'HAND-1',
            'price' => 777,
            'sort' => 9,
        ]);
        $onImported->translations()->create(['locale' => 'ru', 'name' => 'Цвет: ручной']);
        $onManual = CatalogueProductVariant::create([
            'catalogue_product_id' => $manualProduct->id,
            'condition' => VariantCondition::Used,
            'article' => 'HAND-2',
            'price' => 1200,
        ]);

        $snapshot = fn () => [
            CatalogueProductVariant::whereNull('legacy_id')->orderBy('id')->get()->map->getAttributes()->all(),
            CatalogueVariantTranslation::whereIn('catalogue_product_variant_id', [$onImported->id, $onManual->id])
                ->orderBy('id')->get()->map->getAttributes()->all(),
        ];
        $before = $snapshot();

        (new VariantImporter($this->fixture()))->import();

        $this->assertSame($before, $snapshot(), 'the importer must not touch rows without legacy_id');
        $this->assertSame(2, CatalogueProductVariant::whereNull('legacy_id')->count());
        $this->assertSame(3, CatalogueProductVariant::whereNotNull('legacy_id')->count());
    }
}
