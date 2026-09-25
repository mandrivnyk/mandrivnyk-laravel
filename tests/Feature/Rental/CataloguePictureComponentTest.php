<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P-16 (docs/tasks/P-16-product-images.md), "Готово, коли": the
 * `<x-catalogue.picture>` component renders three `<source>` in AVIF, WebP,
 * JPEG order, with explicit `width`/`height` and a non-empty `alt`.
 * Storefront-only — resources/views/components/catalogue/picture.blade.php,
 * not touched by the admin (out of this card's scope).
 */
class CataloguePictureComponentTest extends TestCase
{
    use RefreshDatabase;

    private function makeImage(): CatalogueImage
    {
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        $product = CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => 'tent-4',
            'status' => 'enabled',
            'max_quantity' => 1,
            'servicing_days' => 1,
        ]);

        return CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => 'catalogue/1/photo.jpg',
            'original_filename' => 'photo.jpg',
            'ext' => 'jpg',
            'width' => 2000,
            'height' => 1500,
            'size' => 100000,
            'sort' => 0,
        ]);
    }

    public function test_it_renders_three_sources_in_avif_webp_jpeg_order_with_size_and_alt(): void
    {
        Storage::fake('public');
        $image = $this->makeImage();

        $html = $this->blade(
            '<x-catalogue.picture :image="$image" :alt="$alt" />',
            ['image' => $image, 'alt' => 'Намет Denali 4, варіант новий']
        );

        $this->assertSame(1, substr_count($html, '<picture'));
        $this->assertSame(3, substr_count($html, '<source'));

        $avifPosition = strpos($html, 'image/avif');
        $webpPosition = strpos($html, 'image/webp');
        $jpegPosition = strpos($html, 'image/jpeg');

        $this->assertNotFalse($avifPosition);
        $this->assertNotFalse($webpPosition);
        $this->assertNotFalse($jpegPosition);
        $this->assertTrue($avifPosition < $webpPosition, 'AVIF source must come before WebP');
        $this->assertTrue($webpPosition < $jpegPosition, 'WebP source must come before JPEG');

        $this->assertStringContainsString('width="2000"', $html);
        $this->assertStringContainsString('height="1500"', $html);
        $this->assertStringContainsString('alt="Намет Denali 4, варіант новий"', $html);
    }

    public function test_it_marks_the_image_lazy_by_default(): void
    {
        Storage::fake('public');
        $image = $this->makeImage();

        $html = $this->blade(
            '<x-catalogue.picture :image="$image" alt="Х" />',
            ['image' => $image]
        );

        $this->assertStringContainsString('loading="lazy"', $html);
    }

    public function test_eager_disables_lazy_loading(): void
    {
        Storage::fake('public');
        $image = $this->makeImage();

        $html = $this->blade(
            '<x-catalogue.picture :image="$image" alt="Х" :eager="true" />',
            ['image' => $image]
        );

        $this->assertStringNotContainsString('loading="lazy"', $html);
    }
}
