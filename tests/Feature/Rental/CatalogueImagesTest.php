<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P-16 (docs/tasks/P-16-product-images.md), docs/architecture/rental-schema.md
 * "Зображення товарів і варіантів". Shape and behaviour of `catalogue_images`
 * and `catalogue_variant_image` — no file writes here, that is
 * `ImageDerivativeServiceTest`.
 */
class CatalogueImagesTest extends TestCase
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
            'status' => 'enabled',
            'max_quantity' => 1,
            'servicing_days' => 1,
        ]);
    }

    private function makeImage(CatalogueProduct $product, int $sort = 0): CatalogueImage
    {
        static $n = 0;
        $n++;

        return CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => "catalogue/{$product->id}/photo-{$n}.jpg",
            'original_filename' => "photo-{$n}.jpg",
            'ext' => 'jpg',
            'width' => 2000,
            'height' => 1500,
            'size' => 123456,
            'sort' => $sort,
        ]);
    }

    private function makeVariant(CatalogueProduct $product): CatalogueProductVariant
    {
        return CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
        ]);
    }

    public function test_a_product_has_a_gallery_ordered_by_sort(): void
    {
        $product = $this->makeProduct();
        $second = $this->makeImage($product, 1);
        $first = $this->makeImage($product, 0);

        $this->assertSame(
            [$first->id, $second->id],
            $product->images()->get()->pluck('id')->all()
        );
    }

    public function test_images_relation_declares_explicit_sort_ordering(): void
    {
        $product = $this->makeProduct();

        $this->assertNotEmpty(
            $product->images()->toBase()->orders,
            'CatalogueProduct::images() must declare an explicit sort order'
        );
    }

    public function test_a_variant_with_no_picks_of_its_own_shows_the_product_gallery(): void
    {
        $product = $this->makeProduct();
        $productImage = $this->makeImage($product);
        $variant = $this->makeVariant($product);

        $this->assertCount(0, $variant->images);
        $this->assertSame([$productImage->id], $variant->galleryImages()->pluck('id')->all());
    }

    public function test_a_variant_that_picked_images_shows_only_its_own_picks(): void
    {
        $product = $this->makeProduct();
        $this->makeImage($product); // product-only photo, not picked by the variant
        $variant = $this->makeVariant($product);
        $ownPick = $this->makeImage($product);

        $variant->images()->attach($ownPick->id, ['sort' => 0]);

        $this->assertSame([$ownPick->id], $variant->fresh()->galleryImages()->pluck('id')->all());
    }

    public function test_an_image_with_no_pivot_row_belongs_to_no_variant(): void
    {
        $product = $this->makeProduct();
        $image = $this->makeImage($product);

        $this->assertCount(0, $image->variants);
    }

    public function test_image_variants_relation_reflects_the_pivot(): void
    {
        $product = $this->makeProduct();
        $image = $this->makeImage($product);
        $variant = $this->makeVariant($product);

        $variant->images()->attach($image->id, ['sort' => 0]);

        $this->assertSame([$variant->id], $image->fresh()->variants()->get()->pluck('id')->all());
    }

    public function test_deleting_a_product_removes_its_images_and_the_variant_pivot_rows(): void
    {
        $product = $this->makeProduct();
        $image = $this->makeImage($product);
        $variant = $this->makeVariant($product);
        $variant->images()->attach($image->id, ['sort' => 0]);

        $this->assertDatabaseCount('catalogue_images', 1);
        $this->assertDatabaseCount('catalogue_variant_image', 1);

        $product->delete();

        $this->assertDatabaseCount('catalogue_images', 0);
        $this->assertDatabaseCount('catalogue_variant_image', 0);
    }

    public function test_deleting_a_variant_removes_its_pivot_rows_but_not_the_image(): void
    {
        $product = $this->makeProduct();
        $image = $this->makeImage($product);
        $variant = $this->makeVariant($product);
        $variant->images()->attach($image->id, ['sort' => 0]);

        $variant->delete();

        $this->assertDatabaseCount('catalogue_variant_image', 0);
        $this->assertDatabaseCount('catalogue_images', 1);
    }

    public function test_image_fillable_covers_every_column(): void
    {
        $product = $this->makeProduct();

        $image = CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => 'catalogue/x/photo.jpg',
            'original_filename' => 'photo.jpg',
            'ext' => 'jpg',
            'width' => 1200,
            'height' => 900,
            'size' => 55555,
            'sort' => 4,
            'legacy_id' => 777,
        ]);

        $image = $image->fresh();

        $this->assertSame('catalogue/x/photo.jpg', $image->path);
        $this->assertSame('photo.jpg', $image->original_filename);
        $this->assertSame('jpg', $image->ext);
        $this->assertSame(1200, $image->width);
        $this->assertSame(900, $image->height);
        $this->assertSame(55555, $image->size);
        $this->assertSame(4, $image->sort);
        $this->assertSame(777, $image->legacy_id);
    }

    public function test_image_legacy_id_is_unique(): void
    {
        $product = $this->makeProduct();

        CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => 'catalogue/x/a.jpg',
            'original_filename' => 'a.jpg',
            'ext' => 'jpg',
            'sort' => 0,
            'legacy_id' => 111,
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => 'catalogue/x/b.jpg',
            'original_filename' => 'b.jpg',
            'ext' => 'jpg',
            'sort' => 1,
            'legacy_id' => 111,
        ]);
    }
}
