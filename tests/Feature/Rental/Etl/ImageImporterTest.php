<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Etl\ImageImporter;
use App\Modules\Rental\Etl\LegacyImageFileLocator;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\Rental\FakeLegacyImageSource;
use Tests\TestCase;

/**
 * docs/tasks/E-07-product-images-etl.md. Exercises the transformation rules
 * against fixtures — no connection to the real legacy database or the real
 * `wa-data` mount (CLAUDE.md: "Тести не ходять у легасі-базу"). Legacy files
 * are a real small JPEG written to a throwaway temp directory that stands in
 * for `wa-data/protected/shop/products`, torn down after each test.
 */
class ImageImporterTest extends TestCase
{
    use RefreshDatabase;

    private string $legacyRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->legacyRoot = sys_get_temp_dir().'/e07-legacy-'.Str::random(12);
        mkdir($this->legacyRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->legacyRoot);

        parent::tearDown();
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = "{$dir}/{$item}";
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function jpeg(int $width = 300, int $height = 200): string
    {
        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 90, 140, 200);
        imagefill($image, 0, 0, $background);

        ob_start();
        imagejpeg($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    /**
     * Writes a fixture file under `$this->legacyRoot` at the same shape the
     * real mount has: `<a>/<b>/<productId>/images/<legacyId>.<filename>`.
     * The `<a>/<b>` values themselves are arbitrary here — `LegacyImageFileLocator`
     * does not use them, by design (E-07: "не формулою").
     */
    private function putLegacyFile(int $legacyId, int $productId, string $filename, ?string $bytes = null): void
    {
        $dir = "{$this->legacyRoot}/xx/yy/{$productId}/images";
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents("{$dir}/{$legacyId}.{$filename}", $bytes ?? $this->jpeg());
    }

    private function locator(): LegacyImageFileLocator
    {
        return new LegacyImageFileLocator($this->legacyRoot);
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

    private function makeVariant(int $legacyId, int $productLegacyId): CatalogueProductVariant
    {
        $product = CatalogueProduct::where('legacy_id', $productLegacyId)->firstOrFail();

        return CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
            'legacy_id' => $legacyId,
        ]);
    }

    private function importer(FakeLegacyImageSource $source): ImageImporter
    {
        return new ImageImporter($source, $this->locator(), new ImageDerivativeService, 'public');
    }

    public function test_it_imports_an_image_row_whose_file_exists(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putLegacyFile(5000, 100, 'photo.jpg');

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5000, productId: 100, sort: 3, width: 300, height: 200, size: 12345, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $summary = $this->importer($source)->import();

        $this->assertSame(1, $summary->imagesImported);
        $this->assertSame(0, $summary->imagesSkippedNoFile);

        $image = CatalogueImage::where('legacy_id', 5000)->firstOrFail();
        $product = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        $this->assertSame($product->id, $image->catalogue_product_id);
        $this->assertSame(300, $image->width);
        $this->assertSame(200, $image->height);
        $this->assertSame(12345, $image->size);
        $this->assertSame(3, $image->sort);
        $this->assertSame('photo.jpg', $image->original_filename);
        Storage::disk('public')->assertExists($image->path);
    }

    /**
     * E-07, "Готово, коли": "рядок, що вказує в нікуди, гірший за відсутній
     * рядок" — a legacy row whose file `LegacyImageFileLocator` cannot find
     * must never become a `catalogue_images` row.
     */
    public function test_a_row_with_no_file_on_disk_is_skipped_not_imported_with_a_dangling_path(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        // No putLegacyFile() call for legacy_id 5001 — the row exists in
        // the legacy DB fixture but its file is absent, same as the 514
        // rows measured against the real mount 2026-09-25.

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5001, productId: 100, sort: 0, width: 300, height: 200, size: 999, filename: 'ghost', originalFilename: 'ghost.jpg', ext: 'jpg');

        $summary = $this->importer($source)->import();

        $this->assertSame(0, $summary->imagesImported);
        $this->assertSame(1, $summary->imagesSkippedNoFile);
        $this->assertSame([5001], $summary->skippedNoFileLegacyIds);
        $this->assertNull(CatalogueImage::where('legacy_id', 5001)->first());
    }

    public function test_every_imported_image_carries_a_legacy_id(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putLegacyFile(5000, 100, 'photo.jpg');

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5000, productId: 100, sort: 0, width: 300, height: 200, size: 111, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $this->importer($source)->import();

        $this->assertSame(0, CatalogueImage::whereNull('legacy_id')->count());
    }

    public function test_derivatives_are_generated_for_an_imported_image(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putLegacyFile(5000, 100, 'photo.jpg');

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5000, productId: 100, sort: 0, width: 300, height: 200, size: 111, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $summary = $this->importer($source)->import();

        // width=300 -> only the 160px bucket applies (ImageDerivativeService::applicableWidths),
        // x3 formats = 3 derivatives, deterministic.
        $this->assertSame(3, $summary->derivativesGenerated);

        $image = CatalogueImage::where('legacy_id', 5000)->firstOrFail();
        $service = new ImageDerivativeService;
        foreach (['avif', 'webp', 'jpeg'] as $format) {
            Storage::disk('public')->assertExists($service->derivativePath($image->path, 160, $format));
        }
    }

    public function test_import_is_idempotent_for_rows_files_and_derivatives(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putLegacyFile(5000, 100, 'photo.jpg');

        $source = fn () => (new FakeLegacyImageSource)
            ->addImage(id: 5000, productId: 100, sort: 0, width: 300, height: 200, size: 111, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $first = $this->importer($source())->import();
        $this->assertSame(1, $first->filesCopied);
        $this->assertSame(0, $first->filesAlreadyPresent);
        $this->assertSame(3, $first->derivativesGenerated);
        $this->assertSame(0, $first->imagesWithDerivativesAlreadyPresent);

        $imageIdAfterFirst = CatalogueImage::where('legacy_id', 5000)->value('id');

        $second = $this->importer($source())->import();
        $this->assertSame(0, $second->filesCopied, 'second run must not re-copy an already-present file');
        $this->assertSame(1, $second->filesAlreadyPresent);
        $this->assertSame(0, $second->derivativesGenerated, 'second run must not regenerate already-present derivatives');
        $this->assertSame(1, $second->imagesWithDerivativesAlreadyPresent);

        $this->assertSame(1, CatalogueImage::count(), 'no duplicate row');
        $this->assertSame($imageIdAfterFirst, CatalogueImage::where('legacy_id', 5000)->value('id'), 'existing row updated in place, not recreated');
    }

    public function test_a_variant_image_link_is_created_when_the_target_image_was_imported(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putLegacyFile(5000, 100, 'photo.jpg');
        $variant = $this->makeVariant(9000, 100);

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5000, productId: 100, sort: 0, width: 300, height: 200, size: 111, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg')
            ->addVariantImageLink(skuId: 9000, imageId: 5000);

        $summary = $this->importer($source)->import();

        $this->assertSame(1, $summary->variantLinksImported);
        $this->assertSame(0, $summary->variantLinksSkippedNoImage);

        $image = CatalogueImage::where('legacy_id', 5000)->firstOrFail();
        $this->assertSame([$image->id], $variant->fresh()->images->pluck('id')->all());
    }

    /**
     * The real-data case measured 2026-09-25: sku_id=1935 -> image_id=2476,
     * a row whose file the mirror does not have. The link must not be
     * silently dropped from the count — it is impossible, and the summary
     * says so.
     */
    public function test_a_variant_image_link_pointing_at_a_missing_file_is_skipped_and_counted(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        // legacy_id 5001's file is never written.
        $this->makeVariant(9000, 100);

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5001, productId: 100, sort: 0, width: 300, height: 200, size: 111, filename: 'ghost', originalFilename: 'ghost.jpg', ext: 'jpg')
            ->addVariantImageLink(skuId: 9000, imageId: 5001);

        $summary = $this->importer($source)->import();

        $this->assertSame(0, $summary->variantLinksImported);
        $this->assertSame(1, $summary->variantLinksSkippedNoImage);
        $this->assertSame([9000], $summary->skippedVariantLinkSkuIds);
        $this->assertDatabaseCount('catalogue_variant_image', 0);
    }

    public function test_import_throws_when_the_legacy_product_is_not_yet_imported(): void
    {
        Storage::fake('public');
        // No makeProduct(100) call: catalogue_products has no legacy_id=100 row.
        $this->putLegacyFile(5000, 100, 'photo.jpg');

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5000, productId: 100, sort: 0, width: 300, height: 200, size: 111, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $this->expectException(RuntimeException::class);

        $this->importer($source)->import();
    }
}
