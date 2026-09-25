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
        Location::firstOrCreate(['code' => 'storage'], ['name' => 'Склад', 'role' => LocationRole::Storage, 'address' => '', 'is_active' => true]);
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
            'status' => 'enabled',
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

    public function test_shop_stock_becomes_own_stock_at_the_shop_location(): void
    {
        $source = $this->fixture();
        $source->addShopStockRow(1000, 3)
            ->addShopStockRow(1001, 0); // zero must be skipped

        (new VariantImporter($source))->import();

        $variant1000 = CatalogueProductVariant::where('legacy_id', 1000)->firstOrFail();
        $shop = Location::where('code', 'shop')->firstOrFail();

        $this->assertSame(1, CatalogueVariantStock::count());
        $stock = CatalogueVariantStock::first();
        $this->assertSame($variant1000->id, $stock->catalogue_product_variant_id);
        $this->assertSame($shop->id, $stock->location_id);
        $this->assertSame(3, $stock->quantity);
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

    public function test_warehouse_row_never_touched_by_a_sync_run_becomes_own_stock_at_storage(): void
    {
        $source = $this->fixture();
        $source->addWarehouseStockRow(1001, 4);
        // No addWarehouseSupplierForSku(1001, ...) call: never matched.

        (new VariantImporter($source))->import();

        $this->assertSame(0, CatalogueVariantSupplierStock::count());
        $this->assertSame(1, CatalogueVariantStock::count());

        $stock = CatalogueVariantStock::first();
        $storage = Location::where('code', 'storage')->firstOrFail();
        $variant = CatalogueProductVariant::where('legacy_id', 1001)->firstOrFail();

        $this->assertSame($variant->id, $stock->catalogue_product_variant_id);
        $this->assertSame($storage->id, $stock->location_id);
        $this->assertSame(4, $stock->quantity);
    }

    public function test_import_fails_loudly_when_the_storage_location_is_missing(): void
    {
        $this->makeProduct(200);
        $source = new FakeLegacyVariantSource;
        $source->addVariant(id: 2000, productId: 200, name: 'Test', sku: 'T', barcode: null, price: 10.0);
        // Deliberately no makeLocations() call.

        $this->expectException(RuntimeException::class);

        (new VariantImporter($source))->import();
    }

    public function test_every_imported_model_carries_a_legacy_id(): void
    {
        (new VariantImporter($this->fixture()))->import();

        $this->assertSame(0, CatalogueProductVariant::whereNull('legacy_id')->count());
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
}
