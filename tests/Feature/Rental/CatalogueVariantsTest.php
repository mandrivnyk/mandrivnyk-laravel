<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueVariantStock;
use App\Modules\Rental\Models\CatalogueVariantSupplierStock;
use App\Modules\Rental\Models\CatalogueVariantTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ValueError;

/**
 * Behaviour coverage for P-14 (docs/tasks/P-14-product-variants.md, ADR
 * 0021): `catalogue_product_variants`, its translations and both kinds of
 * stock. No data is populated — that is E-06 — only shape and behaviour.
 */
class CatalogueVariantsTest extends TestCase
{
    use RefreshDatabase;

    private function makeProduct(): CatalogueProduct
    {
        static $n = 0;
        $n++;

        $category = CatalogueCategory::create(['sort' => $n, 'is_active' => true]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => "product-{$n}",
            'article' => "ART-{$n}",
            'status' => 'enabled',
            'max_quantity' => 1,
            'servicing_days' => 1,
        ]);
    }

    private function makeLocation(): Location
    {
        static $n = 0;
        $n++;

        return Location::create([
            'code' => "loc-{$n}",
            'name' => "Location {$n}",
            'role' => LocationRole::Customer,
            'address' => 'Kyiv',
            'is_active' => true,
        ]);
    }

    private function makeSupplier(): Supplier
    {
        static $n = 0;
        $n++;

        return Supplier::create([
            'code' => "SUP-{$n}",
            'name' => "Supplier {$n}",
            'is_active' => true,
        ]);
    }

    public function test_a_variant_saves_with_both_identifiers(): void
    {
        $product = $this->makeProduct();

        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::Used,
            'article' => 'DENALI-70',
            'barcode' => '4820001234567',
            'price' => 3500,
        ]);

        $this->assertSame('DENALI-70', $variant->fresh()->article);
        $this->assertSame('4820001234567', $variant->fresh()->barcode);
    }

    public function test_a_variant_saves_with_only_an_article(): void
    {
        $product = $this->makeProduct();

        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'article' => 'DENALI-70',
        ]);

        $this->assertSame('DENALI-70', $variant->fresh()->article);
        $this->assertNull($variant->fresh()->barcode);
    }

    public function test_a_variant_saves_with_only_a_barcode(): void
    {
        $product = $this->makeProduct();

        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'barcode' => '4820001234567',
        ]);

        $this->assertNull($variant->fresh()->article);
        $this->assertSame('4820001234567', $variant->fresh()->barcode);
    }

    public function test_a_variant_saves_with_neither_identifier(): void
    {
        $product = $this->makeProduct();

        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
        ]);

        $this->assertNull($variant->fresh()->article);
        $this->assertNull($variant->fresh()->barcode);
    }

    public function test_condition_accepts_only_used_or_new(): void
    {
        $product = $this->makeProduct();

        $used = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => 'used',
        ]);
        $new = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => 'new',
        ]);

        $this->assertSame(VariantCondition::Used, $used->fresh()->condition);
        $this->assertSame(VariantCondition::New, $new->fresh()->condition);
    }

    public function test_a_third_condition_value_is_rejected(): void
    {
        $product = $this->makeProduct();

        $this->expectException(ValueError::class);

        CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => 'refurbished',
        ]);
    }

    public function test_two_variants_of_one_product_are_read_in_sort_order(): void
    {
        $product = $this->makeProduct();

        $second = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'sort' => 1,
        ]);
        $first = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::Used,
            'sort' => 0,
        ]);

        $this->assertSame(
            [$first->id, $second->id],
            $product->variants()->get()->pluck('id')->all()
        );
    }

    /**
     * The test above can pass by accident: the `(catalogue_product_id,
     * sort)` index lets MariaDB return already-sorted rows for an
     * equality-on-product query even without an explicit `ORDER BY`
     * (confirmed empirically while writing this test — same optimizer
     * behaviour `CategoryPivotTest::test_both_relations_declare_explicit_sort_ordering`
     * calls out for the category pivot). This asserts the ordering is
     * actually declared in the query.
     */
    public function test_variants_relation_declares_explicit_sort_ordering(): void
    {
        $product = $this->makeProduct();

        $this->assertNotEmpty(
            $product->variants()->toBase()->orders,
            'CatalogueProduct::variants() must declare an explicit sort order'
        );
    }

    public function test_own_stock_and_supplier_stock_do_not_mix_for_a_variant(): void
    {
        $product = $this->makeProduct();
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
        ]);
        $location = $this->makeLocation();
        $supplier = $this->makeSupplier();

        CatalogueVariantStock::create([
            'catalogue_product_variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 3,
        ]);
        CatalogueVariantSupplierStock::create([
            'catalogue_product_variant_id' => $variant->id,
            'supplier_id' => $supplier->id,
            'quantity' => 10,
        ]);

        $this->assertCount(1, $variant->stocks()->get());
        $this->assertSame(3, $variant->stocks()->first()->quantity);

        $this->assertCount(1, $variant->supplierStocks()->get());
        $this->assertSame(10, $variant->supplierStocks()->first()->quantity);
    }

    public function test_deleting_a_product_removes_its_variants_translations_and_both_stocks(): void
    {
        $product = $this->makeProduct();
        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::Used,
        ]);
        $location = $this->makeLocation();
        $supplier = $this->makeSupplier();

        CatalogueVariantTranslation::create([
            'catalogue_product_variant_id' => $variant->id,
            'locale' => 'uk',
            'name' => 'Колір: хакі, Стан: б/в',
        ]);
        CatalogueVariantStock::create([
            'catalogue_product_variant_id' => $variant->id,
            'location_id' => $location->id,
            'quantity' => 1,
        ]);
        CatalogueVariantSupplierStock::create([
            'catalogue_product_variant_id' => $variant->id,
            'supplier_id' => $supplier->id,
            'quantity' => 5,
        ]);

        $this->assertDatabaseCount('catalogue_product_variants', 1);
        $this->assertDatabaseCount('catalogue_variant_translations', 1);
        $this->assertDatabaseCount('catalogue_variant_stocks', 1);
        $this->assertDatabaseCount('catalogue_variant_supplier_stocks', 1);

        $product->delete();

        $this->assertDatabaseCount('catalogue_product_variants', 0);
        $this->assertDatabaseCount('catalogue_variant_translations', 0);
        $this->assertDatabaseCount('catalogue_variant_stocks', 0);
        $this->assertDatabaseCount('catalogue_variant_supplier_stocks', 0);
    }

    public function test_variant_fillable_covers_every_column(): void
    {
        // P-14 "Готово, коли": columns not in #[Fillable] are silently
        // dropped on save (P-04, prices) — assert price survives
        // mass-assignment explicitly, since that is the column most likely
        // to be forgotten.
        $product = $this->makeProduct();

        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'article' => 'ART-1',
            'barcode' => 'BAR-1',
            'price' => 1234.56,
            'is_available' => false,
            'sort' => 3,
            'legacy_id' => 999,
        ]);

        $variant = $variant->fresh();

        $this->assertSame('ART-1', $variant->article);
        $this->assertSame('BAR-1', $variant->barcode);
        $this->assertSame('1234.56', $variant->price);
        $this->assertFalse($variant->is_available);
        $this->assertSame(3, $variant->sort);
        $this->assertSame(999, $variant->legacy_id);
    }
}
