<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Etl\ImageImporter;
use App\Modules\Rental\Etl\LegacyDerivativeSelector;
use App\Modules\Rental\Etl\LegacyImageDerivativeLocator;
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
 * docs/tasks/E-07-product-images-etl.md, extended by
 * docs/tasks/E-08-images-from-derivatives.md. Exercises the transformation
 * rules against fixtures — no connection to the real legacy database or the
 * real `wa-data` mount (CLAUDE.md: "Тести не ходять у легасі-базу"). Legacy
 * files are real small images (GD-generated JPEG/WebP) written to two
 * throwaway temp directories that stand in for `wa-data/protected/shop/products`
 * (`$this->legacyRoot`, E-07) and `wa-data/public/shop/products`
 * (`$this->legacyPublicRoot`, E-08), both torn down after each test.
 */
class ImageImporterTest extends TestCase
{
    use RefreshDatabase;

    private string $legacyRoot;

    private string $legacyPublicRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->legacyRoot = sys_get_temp_dir().'/e07-legacy-'.Str::random(12);
        mkdir($this->legacyRoot, 0777, true);

        $this->legacyPublicRoot = sys_get_temp_dir().'/e08-legacy-public-'.Str::random(12);
        mkdir($this->legacyPublicRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->legacyRoot);
        $this->removeDirectory($this->legacyPublicRoot);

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

    private function webp(int $width = 300, int $height = 200): string
    {
        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 200, 90, 140);
        imagefill($image, 0, 0, $background);

        ob_start();
        imagewebp($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function gif(int $width = 300, int $height = 200): string
    {
        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 140, 200, 90);
        imagefill($image, 0, 0, $background);

        ob_start();
        imagegif($image);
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

    /**
     * Writes a fixture legacy-generated *copy* under `$this->legacyPublicRoot`
     * at the same shape the real `wa-data/public` mount has:
     * `<a>/<b>/<productId>/images/<legacyId>/<filename>` — no image-id prefix
     * on the filename itself, matching the real mirror (E-08:
     * `LegacyImageDerivativeLocator`'s docblock).
     */
    private function putDerivativeFile(int $legacyId, int $productId, string $filename, string $bytes): void
    {
        $dir = "{$this->legacyPublicRoot}/xx/yy/{$productId}/images/{$legacyId}";
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents("{$dir}/{$filename}", $bytes);
    }

    private function locator(): LegacyImageFileLocator
    {
        return new LegacyImageFileLocator($this->legacyRoot);
    }

    private function derivativeLocator(): LegacyImageDerivativeLocator
    {
        return new LegacyImageDerivativeLocator($this->legacyPublicRoot);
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
        return new ImageImporter(
            $source,
            $this->locator(),
            $this->derivativeLocator(),
            new LegacyDerivativeSelector,
            new ImageDerivativeService,
            'public',
        );
    }

    private function importerWithSelector(FakeLegacyImageSource $source, LegacyDerivativeSelector $selector): ImageImporter
    {
        return new ImageImporter(
            $source,
            $this->locator(),
            $this->derivativeLocator(),
            $selector,
            new ImageDerivativeService,
            'public',
        );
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
        $this->assertSame(CatalogueImage::SOURCE_ORIGINAL, $image->source);
        Storage::disk('public')->assertExists($image->path);
    }

    /**
     * E-07/E-08, "Готово, коли": "рядок, що вказує в нікуди, гірший за
     * відсутній рядок" — a legacy row with no source at all, neither a
     * protected original nor a public copy, must never become a
     * `catalogue_images` row.
     */
    public function test_a_row_with_no_file_and_no_copy_anywhere_is_skipped_not_imported_with_a_dangling_path(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        // No putLegacyFile() and no putDerivativeFile() call for legacy_id
        // 5001 — the row exists in the legacy DB fixture but neither its
        // original nor any copy exists, same as the 9 GIF-only rows
        // measured against the real mount 2026-09-25.

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5001, productId: 100, sort: 0, width: 300, height: 200, size: 999, filename: 'ghost', originalFilename: 'ghost.jpg', ext: 'jpg');

        $summary = $this->importer($source)->import();

        $this->assertSame(0, $summary->imagesImported);
        $this->assertSame(1, $summary->imagesSkippedNoFile);
        $this->assertSame([5001], $summary->skippedNoFileLegacyIds);
        $this->assertNull(CatalogueImage::where('legacy_id', 5001)->first());
    }

    /**
     * E-08, "Готово, коли": "коли оригіналу немає, береться найширша копія".
     * No `putLegacyFile()` call — only a public copy exists — so `source`
     * must be `derivative` and width/height/size must come from the actual
     * file, not the (deliberately wrong) legacy row values.
     */
    public function test_it_falls_back_to_the_widest_copy_when_no_original_survives(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $bytes = $this->jpeg(width: 500, height: 300);
        $this->putDerivativeFile(5002, 100, 'photo.750x0.jpg', $bytes);

        // The legacy row's own width/height/size describe the vanished
        // original — deliberately different from the copy's real 500x300 —
        // so the assertions below only pass if the importer measures the
        // actual file instead of trusting these.
        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5002, productId: 100, sort: 0, width: 9999, height: 9999, size: 111, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $summary = $this->importer($source)->import();

        $this->assertSame(1, $summary->imagesImported);
        $this->assertSame(0, $summary->imagesImportedFromOriginal);
        $this->assertSame(1, $summary->imagesImportedFromDerivative);
        $this->assertSame(0, $summary->imagesSkippedNoFile);

        $image = CatalogueImage::where('legacy_id', 5002)->firstOrFail();
        $this->assertSame(CatalogueImage::SOURCE_DERIVATIVE, $image->source);
        $this->assertSame(500, $image->width);
        $this->assertSame(300, $image->height);
        $this->assertSame(strlen($bytes), $image->size);
        $this->assertSame('jpg', $image->ext);
        Storage::disk('public')->assertExists($image->path);
        $this->assertSame($bytes, Storage::disk('public')->get($image->path));
    }

    /**
     * E-08, "Готово, коли": "коли [оригінал] є — оригінал, навіть якщо копія
     * ширша (такого не буває, але правило має бути однозначним)".
     */
    public function test_the_original_wins_over_a_wider_copy_when_both_exist(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putLegacyFile(5003, 100, 'photo.jpg', $this->jpeg(width: 300, height: 200));
        // A copy that is, deliberately, wider than the original.
        $this->putDerivativeFile(5003, 100, 'photo.970.jpg', $this->jpeg(width: 900, height: 600));

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5003, productId: 100, sort: 0, width: 300, height: 200, size: 111, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $summary = $this->importer($source)->import();

        $this->assertSame(1, $summary->imagesImportedFromOriginal);
        $this->assertSame(0, $summary->imagesImportedFromDerivative);

        $image = CatalogueImage::where('legacy_id', 5003)->firstOrFail();
        $this->assertSame(CatalogueImage::SOURCE_ORIGINAL, $image->source);
        $this->assertSame(300, $image->width);
    }

    /**
     * E-08: "порівнюй за шириною ... беремо jpg або webp — що ширше; якщо
     * ширини рівні, jpg". Three candidate copies: a wider webp must win over
     * a narrower jpg; a same-width jpg/webp tie must resolve to jpg.
     */
    public function test_among_copies_the_widest_wins_and_jpg_wins_a_tie_with_webp(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(5004, 100, 'photo.320.jpg', $this->jpeg(width: 320, height: 200));
        $this->putDerivativeFile(5004, 100, 'photo.400.webp', $this->webp(width: 400, height: 250));
        $this->putDerivativeFile(5004, 100, 'photo.400.jpg', $this->jpeg(width: 400, height: 250));

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5004, productId: 100, sort: 0, width: 1, height: 1, size: 1, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $this->importer($source)->import();

        $image = CatalogueImage::where('legacy_id', 5004)->firstOrFail();
        $this->assertSame(400, $image->width);
        $this->assertSame('jpg', $image->ext);
    }

    /**
     * E-09: GIF is now an accepted source. Measured against the real mirror
     * 2026-09-25: 9 of the 514 rows E-07/E-08 left unresolved have *only*
     * GIF copies (the vanished original was itself a GIF, mostly sizing
     * diagrams) — all nine are static, and this is the shape they take.
     */
    public function test_a_row_with_only_a_static_gif_copy_is_imported_from_it(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(5005, 100, 'diagram.970.gif', $this->gif(width: 400, height: 320));

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5005, productId: 100, sort: 0, width: 400, height: 320, size: 111, filename: 'diagram', originalFilename: 'diagram.gif', ext: 'gif');

        $summary = $this->importer($source)->import();

        $this->assertSame(1, $summary->imagesImported);
        $this->assertSame(0, $summary->imagesImportedFromOriginal);
        $this->assertSame(1, $summary->imagesImportedFromDerivative);
        $this->assertSame(0, $summary->imagesSkippedNoFile);
        $this->assertSame([], $summary->animatedGifLegacyIds, 'a static GIF must not be flagged as animated');

        $image = CatalogueImage::where('legacy_id', 5005)->firstOrFail();
        $this->assertSame(CatalogueImage::SOURCE_DERIVATIVE, $image->source);
        $this->assertSame('gif', $image->ext);
        $this->assertSame(400, $image->width);
        Storage::disk('public')->assertExists($image->path);
    }

    /**
     * E-09: "рядок, для якого не знайшлося придатної копії, звітується з
     * legacy_id і причиною" — a row with genuinely no source at all (no
     * candidate files whatsoever) still gets a reason, not just a bare id.
     */
    public function test_a_skipped_row_carries_a_reason_alongside_its_legacy_id(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5001, productId: 100, sort: 0, width: 300, height: 200, size: 999, filename: 'ghost', originalFilename: 'ghost.jpg', ext: 'jpg');

        $summary = $this->importer($source)->import();

        $this->assertArrayHasKey(5001, $summary->skippedNoFileReasons);
        $this->assertNotSame('', $summary->skippedNoFileReasons[5001]);
    }

    /**
     * The other half of the previous test's reason: when candidates exist
     * but none of them match the (here, narrowed) accepted-extension list,
     * the reason must name the formats actually found, not just say "no
     * file at all".
     */
    public function test_a_skipped_rows_reason_names_the_rejected_extension_when_copies_exist(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(5005, 100, 'diagram.970.gif', $this->gif(width: 400, height: 320));

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5005, productId: 100, sort: 0, width: 400, height: 320, size: 111, filename: 'diagram', originalFilename: 'diagram.gif', ext: 'gif');

        $narrowSelector = new LegacyDerivativeSelector(['jpg', 'jpeg', 'webp']);
        $summary = $this->importerWithSelector($source, $narrowSelector)->import();

        $this->assertSame(1, $summary->imagesSkippedNoFile);
        $this->assertSame([5005], $summary->skippedNoFileLegacyIds);
        $this->assertStringContainsString('gif', $summary->skippedNoFileReasons[5005]);
    }

    /**
     * E-08, "Якщо оригінали таки знайдуться": a row already imported with
     * `source = derivative` must flip to `source = original` — new `path`,
     * new width/height/size from the legacy row — the moment a later run
     * can locate the protected original. The stale derivative-sourced file
     * is left on disk, unreferenced (P-16's precedent for deleted rows).
     */
    public function test_a_later_run_replaces_a_derivative_row_with_the_original_once_it_appears(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(5006, 100, 'photo.750x0.jpg', $this->jpeg(width: 500, height: 300));

        $source = fn () => (new FakeLegacyImageSource)
            ->addImage(id: 5006, productId: 100, sort: 0, width: 300, height: 200, size: 111, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $this->importer($source())->import();
        $firstPass = CatalogueImage::where('legacy_id', 5006)->firstOrFail();
        $this->assertSame(CatalogueImage::SOURCE_DERIVATIVE, $firstPass->source);
        $staleDerivativePath = $firstPass->path;
        $imageId = $firstPass->id;

        // The original shows up on a later run (e.g. restored from a backup).
        $this->putLegacyFile(5006, 100, 'photo.jpg', $this->jpeg(width: 300, height: 200));

        $summary = $this->importer($source())->import();

        $secondPass = CatalogueImage::where('legacy_id', 5006)->firstOrFail();
        $this->assertSame($imageId, $secondPass->id, 'same row, updated in place');
        $this->assertSame(CatalogueImage::SOURCE_ORIGINAL, $secondPass->source);
        $this->assertSame(300, $secondPass->width);
        $this->assertNotSame($staleDerivativePath, $secondPass->path);
        $this->assertSame(1, $summary->imagesImportedFromOriginal);
        $this->assertSame(0, $summary->imagesImportedFromDerivative);
        Storage::disk('public')->assertExists($secondPass->path);
        // The stale derivative-sourced file is left behind, not cleaned up
        // — a deliberate choice (see ImageImporter's docblock), not a bug.
        Storage::disk('public')->assertExists($staleDerivativePath);
        $this->assertSame(1, CatalogueImage::count(), 'still no duplicate row');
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

    /**
     * P-28 (docs/tasks/P-28-gallery-editing.md): "повторний прогін
     * rental:catalogue:images:import не видаляє й не перенумеровує ручні
     * рядки" — `ImageImporter::importImages()` only ever touches rows via
     * `updateOrCreate(['legacy_id' => ...], ...)`, so a row with no
     * `legacy_id` at all (added by `GalleryEditor::addImage()` through the
     * "Зображення" section's own upload button) is never in scope for any
     * query the importer runs. Proven by running a real import alongside a
     * hand-made row and asserting every one of its columns, not just its
     * continued existence — a bug that reset `sort` or renamed `path` while
     * leaving the row itself in place would still pass a bare "still
     * exists" check.
     */
    public function test_a_manual_row_without_legacy_id_survives_a_re_import_untouched(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct(100);
        $this->putLegacyFile(5000, 100, 'photo.jpg');

        Storage::disk('public')->put("catalogue/{$product->id}/manual.jpg", 'hand-uploaded-bytes');
        $manual = CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => "catalogue/{$product->id}/manual.jpg",
            'original_filename' => 'manual.jpg',
            'ext' => 'jpg',
            'width' => 640,
            'height' => 480,
            'size' => strlen('hand-uploaded-bytes'),
            'sort' => 7,
            'source' => CatalogueImage::SOURCE_ORIGINAL,
        ]);

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5000, productId: 100, sort: 0, width: 300, height: 200, size: 111, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $this->importer($source)->import();
        $this->importer($source)->import();

        $manual->refresh();
        $this->assertSame($product->id, $manual->catalogue_product_id);
        $this->assertSame("catalogue/{$product->id}/manual.jpg", $manual->path);
        $this->assertSame('manual.jpg', $manual->original_filename);
        $this->assertSame(640, $manual->width);
        $this->assertSame(480, $manual->height);
        $this->assertSame(7, $manual->sort);
        $this->assertNull($manual->legacy_id);
        $this->assertSame(CatalogueImage::SOURCE_ORIGINAL, $manual->source);
        $this->assertSame(2, CatalogueImage::count(), 'the manual row and the one legacy row, no duplicates');
        Storage::disk('public')->assertExists($manual->path);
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

    /**
     * P-52: a photo removed through the gallery is not brought back by the
     * next run, and the run says so (count and ids), rather than skipping it
     * silently. Its variant link goes with it, counted separately.
     */
    public function test_a_photo_removed_through_the_gallery_is_not_recreated_and_the_summary_names_it(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->makeVariant(900, 100);
        $this->putLegacyFile(5000, 100, 'a.jpg');
        $this->putLegacyFile(5001, 100, 'b.jpg');
        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5000, productId: 100, sort: 0, width: 300, height: 200, size: 1, filename: 'a', originalFilename: 'a.jpg', ext: 'jpg')
            ->addImage(id: 5001, productId: 100, sort: 1, width: 300, height: 200, size: 1, filename: 'b', originalFilename: 'b.jpg', ext: 'jpg')
            ->addVariantImageLink(skuId: 900, imageId: 5000);
        $this->importer($source)->import();

        (new \App\Modules\Rental\Images\GalleryEditor(new ImageDerivativeService, 'public'))
            ->deleteImage(CatalogueImage::where('legacy_id', 5000)->firstOrFail());

        $summary = $this->importer($source)->import();

        $this->assertDatabaseMissing('catalogue_images', ['legacy_id' => 5000]);
        $this->assertDatabaseHas('catalogue_images', ['legacy_id' => 5001]);
        $this->assertSame(1, $summary->imagesSkippedRemoved);
        $this->assertSame([5000], $summary->skippedRemovedLegacyIds);
        $this->assertSame(1, $summary->imagesImported);
        $this->assertSame(0, $summary->imagesSkippedNoFile, 'a removed photo is not reported as a missing file');
        $this->assertSame(1, $summary->variantLinksSkippedRemoved);
        $this->assertSame(0, $summary->variantLinksSkippedNoImage);
        $this->assertSame(0, \DB::table('catalogue_variant_image')->count());
    }

    /**
     * P-56, the point of the card: a trace of a *category* picture with
     * legacy_id N lives in another id space and must not stop the importer
     * creating the *product* picture with the same N.
     */
    public function test_a_category_trace_does_not_block_a_product_image_with_the_same_legacy_id(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putLegacyFile(42, 100, 'a.jpg');
        \App\Modules\Rental\Models\CatalogueImageRemoval::create(['source' => 'category', 'legacy_id' => 42, 'removed_at' => now()]);
        $source = (new FakeLegacyImageSource)
            ->addImage(id: 42, productId: 100, sort: 0, width: 300, height: 200, size: 1, filename: 'a', originalFilename: 'a.jpg', ext: 'jpg');

        $summary = $this->importer($source)->import();

        $this->assertDatabaseHas('catalogue_images', ['legacy_id' => 42]);
        $this->assertSame(0, $summary->imagesSkippedRemoved);
        $this->assertSame(1, $summary->imagesImported);
    }

    /** The other way round: a *product* trace with legacy_id N still blocks the product picture N. */
    public function test_a_product_trace_still_blocks_the_product_image_with_that_legacy_id(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putLegacyFile(42, 100, 'a.jpg');
        \App\Modules\Rental\Models\CatalogueImageRemoval::create(['source' => 'product', 'legacy_id' => 42, 'removed_at' => now()]);
        $source = (new FakeLegacyImageSource)
            ->addImage(id: 42, productId: 100, sort: 0, width: 300, height: 200, size: 1, filename: 'a', originalFilename: 'a.jpg', ext: 'jpg');

        $summary = $this->importer($source)->import();

        $this->assertDatabaseMissing('catalogue_images', ['legacy_id' => 42]);
        $this->assertSame(1, $summary->imagesSkippedRemoved);
        $this->assertSame([42], $summary->skippedRemovedLegacyIds);
    }

    /**
     * The empty-database case that ruled out reading the disk (P-52): no
     * rows, no files and no trace is a first import, and creates everything.
     */
    public function test_an_empty_database_without_a_trace_imports_everything(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putLegacyFile(5000, 100, 'a.jpg');
        $source = (new FakeLegacyImageSource)
            ->addImage(id: 5000, productId: 100, sort: 0, width: 300, height: 200, size: 1, filename: 'a', originalFilename: 'a.jpg', ext: 'jpg');

        $summary = $this->importer($source)->import();

        $this->assertSame(1, $summary->imagesImported);
        $this->assertSame(0, $summary->imagesSkippedRemoved);
    }
}
