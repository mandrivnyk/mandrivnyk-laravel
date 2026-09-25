<?php

namespace Tests\Unit\Rental\Images;

use App\Modules\Rental\Images\ImageDerivativeService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P-16 (docs/tasks/P-16-product-images.md), "Готово, коли": the derivative
 * service turns a test JPEG into AVIF, WebP and JPEG at four widths, files
 * really land on disk, and a narrow original does not get upscaled
 * derivatives. `Storage::fake('public')` per CLAUDE.md — no real writes to
 * `storage/app/public`, no `storage:link`.
 */
class ImageDerivativeServiceTest extends TestCase
{
    private function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 120, 170, 90);
        imagefill($image, 0, 0, $background);

        ob_start();
        imagejpeg($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    public function test_it_generates_avif_webp_and_jpeg_at_four_widths_and_the_files_land_on_disk(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('catalogue/1/photo.jpg', $this->jpeg(2000, 1500));

        $service = new ImageDerivativeService();
        $written = $service->generate('catalogue/1/photo.jpg');

        $this->assertCount(12, $written, 'four widths x three formats = twelve derivatives');

        foreach (ImageDerivativeService::WIDTHS as $width) {
            foreach (['avif', 'webp', 'jpeg'] as $format) {
                $path = $service->derivativePath('catalogue/1/photo.jpg', $width, $format);
                Storage::disk('public')->assertExists($path);
            }
        }
    }

    public function test_a_narrow_original_does_not_produce_upscaled_derivatives(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('catalogue/1/small.jpg', $this->jpeg(300, 200));

        $service = new ImageDerivativeService();
        $service->generate('catalogue/1/small.jpg');

        // 300px wide: 160 fits, 400/800/1600 would all upscale — none of
        // those three widths may exist, in any format.
        foreach ([400, 800, 1600] as $width) {
            foreach (['avif', 'webp', 'jpeg'] as $format) {
                $path = $service->derivativePath('catalogue/1/small.jpg', $width, $format);
                Storage::disk('public')->assertMissing($path);
            }
        }

        foreach (['avif', 'webp', 'jpeg'] as $format) {
            $path = $service->derivativePath('catalogue/1/small.jpg', 160, $format);
            Storage::disk('public')->assertExists($path);
        }
    }

    public function test_applicable_widths_filters_out_anything_wider_than_the_original(): void
    {
        $service = new ImageDerivativeService();

        $this->assertSame([160], $service->applicableWidths(300));
        $this->assertSame([160, 400], $service->applicableWidths(400));
        $this->assertSame(ImageDerivativeService::WIDTHS, $service->applicableWidths(1600));
    }

    public function test_applicable_widths_assumes_everything_fits_when_the_original_width_is_unknown(): void
    {
        // Legacy rows the ETL could not backfill a width for (nullable
        // `catalogue_images.width` per the card) must not silently lose
        // every derivative.
        $service = new ImageDerivativeService();

        $this->assertSame(ImageDerivativeService::WIDTHS, $service->applicableWidths(null));
    }

    public function test_derivative_path_is_predictable_from_the_original_name_and_target_width(): void
    {
        $service = new ImageDerivativeService();

        $this->assertSame(
            'catalogue/1/photo-800.avif',
            $service->derivativePath('catalogue/1/photo.jpg', 800, 'avif')
        );
        $this->assertSame(
            'catalogue/1/photo-160.jpg',
            $service->derivativePath('catalogue/1/photo.jpg', 160, 'jpeg')
        );
    }
}
