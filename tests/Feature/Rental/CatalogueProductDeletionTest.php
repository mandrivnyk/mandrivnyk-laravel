<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueVariantSupplierStock;
use App\Modules\Rental\Models\CatalogueVariantTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Models\RentalTariffTier;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * docs/tasks/P-23-delete-product.md, "Готово, коли": deleting a product takes
 * everything that *is part of* the product with it and leaves everything that
 * is operational history holding it back. The structural side — which foreign
 * key carries which ON DELETE rule — is asserted in `SchemaTest`; this is the
 * behaviour those rules are there to produce, exercised by actually deleting
 * a row rather than reading `information_schema`.
 */
class CatalogueProductDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_product_takes_its_parts_and_leaves_the_files_on_disk(): void
    {
        Storage::fake('public');

        $product = $this->makeProduct();
        $otherCategory = CatalogueCategory::create(['sort' => 99, 'is_active' => true]);
        $product->categories()->attach($otherCategory->id, ['sort' => 0]);

        CatalogueProductTranslation::create([
            'catalogue_product_id' => $product->id,
            'locale' => 'uk',
            'name' => 'Намет на 4 особи',
        ]);

        $tariff = RentalTariff::create([
            'catalogue_product_id' => $product->id,
            'currency' => 'UAH',
            'price_next' => 60,
            'tier_count' => 14,
        ]);
        RentalTariffTier::create(['tariff_id' => $tariff->id, 'day' => 1, 'price' => 100]);

        $variant = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::Used,
            'article' => 'ART-1',
        ]);
        CatalogueVariantTranslation::create([
            'catalogue_product_variant_id' => $variant->id,
            'locale' => 'uk',
            'name' => 'Б/в',
        ]);
        $supplier = Supplier::create(['code' => 'own', 'name' => 'Власний склад', 'is_active' => true]);
        CatalogueVariantSupplierStock::create([
            'catalogue_product_variant_id' => $variant->id,
            'supplier_id' => $supplier->id,
            'quantity' => 2,
        ]);

        $image = CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => "catalogue/{$product->id}/photo.jpg",
            'original_filename' => 'photo.jpg',
            'ext' => 'jpg',
            'width' => 2000,
            'height' => 1500,
            'size' => 123456,
            'sort' => 0,
        ]);
        $variant->images()->attach($image->id, ['sort' => 0]);
        Storage::disk('public')->put($image->path, 'not-a-real-jpeg');

        $product->delete();

        $this->assertDatabaseMissing('catalogue_products', ['id' => $product->id]);
        $this->assertDatabaseMissing('catalogue_product_translations', ['catalogue_product_id' => $product->id]);
        $this->assertDatabaseMissing('catalogue_category_product', ['catalogue_product_id' => $product->id]);
        $this->assertDatabaseMissing('rental_tariffs', ['id' => $tariff->id]);
        $this->assertDatabaseMissing('rental_tariff_tiers', ['tariff_id' => $tariff->id]);
        $this->assertDatabaseMissing('catalogue_product_variants', ['id' => $variant->id]);
        $this->assertDatabaseMissing('catalogue_variant_translations', ['catalogue_product_variant_id' => $variant->id]);
        $this->assertDatabaseMissing('catalogue_variant_supplier_stocks', ['catalogue_product_variant_id' => $variant->id]);
        $this->assertDatabaseMissing('catalogue_variant_image', ['catalogue_image_id' => $image->id]);
        $this->assertDatabaseMissing('catalogue_images', ['id' => $image->id]);

        // P-16's standing decision, which P-23 explicitly does not revisit:
        // the rows go, the files stay. An acknowledged leak, not an oversight
        // — and a test, so nobody "fixes" it silently.
        Storage::disk('public')->assertExists($image->path);
    }

    public function test_a_product_with_a_fleet_unit_cannot_be_deleted(): void
    {
        $product = $this->makeProduct();
        $location = Location::create([
            'code' => 'kyiv',
            'name' => 'Київ',
            'role' => LocationRole::Customer,
            'address' => 'Київ, Велика Васильківська 1',
            'is_active' => true,
        ]);
        FleetUnit::create([
            'catalogue_product_id' => $product->id,
            'inventory_no' => 'INV-001',
            'size' => 'M',
            'current_location_id' => $location->id,
            'status' => FleetUnitStatus::Ready,
            'acquired_at' => now()->toDateString(),
        ]);

        // The database refuses it (RESTRICT, asserted structurally in
        // SchemaTest). Turning this into a sentence for the manager instead
        // of a 500 is P-23's second half, on the Filament actions.
        try {
            $product->delete();
            $this->fail('a product held by a fleet unit must not be deletable');
        } catch (QueryException $e) {
            $this->assertStringContainsString('fleet_units', $e->getMessage());
        }

        $this->assertDatabaseHas('catalogue_products', ['id' => $product->id]);
        $this->assertSame(1, DB::table('fleet_units')->where('catalogue_product_id', $product->id)->count());
    }

    private function makeProduct(array $overrides = []): CatalogueProduct
    {
        static $n = 0;
        $n++;

        $category = CatalogueCategory::create(['sort' => $n, 'is_active' => true]);

        return CatalogueProduct::create(array_merge([
            'catalogue_category_id' => $category->id,
            'slug' => "product-{$n}",
            'status' => 'enabled',
            'max_quantity' => 5,
            'servicing_days' => 1,
        ], $overrides));
    }
}
