<?php

namespace Tests\Unit\Rental\Images;

use App\Modules\Rental\Images\ImageDerivativeService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P-16 (docs/tasks/P-16-product-images.md), "Готово, коли": the derivative
 * service turns a test JPEG into AVIF, WebP and JPEG at four widths, files
 * really land on disk, and a narrow original does not get upscaled
 * derivatives. Extended by docs/tasks/E-09-images-small-and-gif.md: a
 * source narrower than every configured width still gets one derivative
 * per format at its own width, and a GIF source decodes the same as any
 * other. `Storage::fake('public')` per CLAUDE.md — no real writes to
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

    private function gif(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 90, 170, 120);
        imagefill($image, 0, 0, $background);

        ob_start();
        imagegif($image);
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

    /**
     * E-09, docs/tasks/E-09-images-small-and-gif.md: a source narrower than
     * every configured width (160/400/800/1600) must still get exactly one
     * derivative per format, at the source's own width — never wider than
     * the source, and never the empty list `applicableWidths()` used to
     * return for this case (which left the row with zero derivatives at
     * all — `legacy_id = 2716`, 80 px, the row that first surfaced this).
     */
    public function test_applicable_widths_falls_back_to_the_original_width_when_narrower_than_every_target(): void
    {
        $service = new ImageDerivativeService();

        $this->assertSame([80], $service->applicableWidths(80));
        $this->assertSame([1], $service->applicableWidths(1));
        $this->assertSame([159], $service->applicableWidths(159));
    }

    /**
     * The boundary itself is unaffected by the fallback: a source exactly
     * at a configured width still yields that configured width, not a
     * duplicate or an extra entry.
     */
    public function test_applicable_widths_at_exactly_the_smallest_target_is_unaffected_by_the_fallback(): void
    {
        $service = new ImageDerivativeService();

        $this->assertSame([160], $service->applicableWidths(160));
    }

    /**
     * E-09, "Готово, коли": "тест на фікстурі: джерело, вужче за 160 px,
     * дає рівно одну похідну на формат, у ширині джерела, і не ширшу за
     * джерело." 80 px matches the real `legacy_id = 2716` case measured
     * 2026-09-25.
     */
    public function test_a_source_narrower_than_every_target_gets_exactly_one_derivative_per_format_at_its_own_width(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('catalogue/1/tiny.jpg', $this->jpeg(80, 41));

        $service = new ImageDerivativeService();
        $written = $service->generate('catalogue/1/tiny.jpg');

        $this->assertCount(3, $written, 'one width x three formats');

        foreach (['avif', 'webp', 'jpeg'] as $format) {
            $path = $service->derivativePath('catalogue/1/tiny.jpg', 80, $format);
            Storage::disk('public')->assertExists($path);
        }

        // Never a derivative wider than the 80px source, at any width.
        foreach (ImageDerivativeService::WIDTHS as $width) {
            foreach (['avif', 'webp', 'jpeg'] as $format) {
                $path = $service->derivativePath('catalogue/1/tiny.jpg', $width, $format);
                Storage::disk('public')->assertMissing($path);
            }
        }
    }

    /**
     * E-09, "Готово, коли": "тест на фікстурі: статичний GIF читається й
     * дає AVIF, WebP і JPEG." GD's `imagecreatefromstring()` decodes a GIF
     * exactly like a JPEG/WebP/PNG source — no branch needed in this
     * service, GIF just needs to be an accepted upstream source
     * (`LegacyDerivativeSelector`).
     */
    public function test_a_gif_source_is_read_and_produces_avif_webp_and_jpeg_derivatives(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('catalogue/1/diagram.gif', $this->gif(400, 320));

        $service = new ImageDerivativeService();
        $written = $service->generate('catalogue/1/diagram.gif');

        $this->assertNotEmpty($written);

        foreach (['avif', 'webp', 'jpeg'] as $format) {
            $path = $service->derivativePath('catalogue/1/diagram.gif', 160, $format);
            Storage::disk('public')->assertExists($path);
        }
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
