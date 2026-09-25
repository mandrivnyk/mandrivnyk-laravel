<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\ImageImporter;
use App\Modules\Rental\Etl\ImageReconciler;
use App\Modules\Rental\Etl\LegacyDerivativeSelector;
use App\Modules\Rental\Etl\LegacyImageDerivativeLocator;
use App\Modules\Rental\Etl\LegacyImageFileLocator;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Rental\FakeLegacyImageSource;
use Tests\TestCase;

/**
 * docs/tasks/E-07-product-images-etl.md, "Готово, коли", extended by
 * docs/tasks/E-08-images-from-derivatives.md — in particular the card's
 * головний criterion: the reconciler must catch a file removed from disk
 * and name its `legacy_id`, and it must do so by checking every row, not a
 * sample, regardless of whether the row's source is an original or a
 * legacy-generated copy. Fixtures only (CLAUDE.md: "Тести не ходять у
 * легасі-базу").
 */
class ImageReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private string $legacyRoot;

    private string $legacyPublicRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->legacyRoot = sys_get_temp_dir().'/e07-reconciler-'.Str::random(12);
        mkdir($this->legacyRoot, 0777, true);

        $this->legacyPublicRoot = sys_get_temp_dir().'/e08-reconciler-public-'.Str::random(12);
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
        foreach (scandir($dir) as $item) {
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
     * @return int the real byte size of the fixture JPEG written, so callers
     *             can pass a `size` to `FakeLegacyImageSource::addImage()` that
     *             actually matches the file on disk — a mismatched fixture
     *             would otherwise trip `checkFilesExistOnDisk()`'s size check
     *             itself, same as a real legacy/disk drift would.
     */
    private function putLegacyFile(int $legacyId, int $productId, string $filename): int
    {
        $dir = "{$this->legacyRoot}/xx/yy/{$productId}/images";
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $bytes = $this->jpeg();
        file_put_contents("{$dir}/{$legacyId}.{$filename}", $bytes);

        return strlen($bytes);
    }

    /**
     * Writes a fixture legacy-generated copy under `$this->legacyPublicRoot`,
     * same shape `LegacyImageDerivativeLocator` expects — E-08.
     */
    private function putDerivativeFile(int $legacyId, int $productId, string $filename, int $width = 500, int $height = 300): string
    {
        $dir = "{$this->legacyPublicRoot}/xx/yy/{$productId}/images/{$legacyId}";
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $bytes = $this->jpeg($width, $height);
        file_put_contents("{$dir}/{$filename}", $bytes);

        return $bytes;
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

    /**
     * Imports three images (legacy_id 6000, 6001, 6002) for one product and
     * returns the fixture source the reconciler must be built against — the
     * same source, so `checkFilesExistOnDisk()` is the only thing under
     * test, not a discrepancy between two different fixture reads.
     */
    private function importThreeImages(): FakeLegacyImageSource
    {
        $this->makeProduct(100);
        $sizeA = $this->putLegacyFile(6000, 100, 'a.jpg');
        $sizeB = $this->putLegacyFile(6001, 100, 'b.jpg');
        $sizeC = $this->putLegacyFile(6002, 100, 'c.jpg');

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 6000, productId: 100, sort: 0, width: 300, height: 200, size: $sizeA, filename: 'a', originalFilename: 'a.jpg', ext: 'jpg')
            ->addImage(id: 6001, productId: 100, sort: 1, width: 300, height: 200, size: $sizeB, filename: 'b', originalFilename: 'b.jpg', ext: 'jpg')
            ->addImage(id: 6002, productId: 100, sort: 2, width: 300, height: 200, size: $sizeC, filename: 'c', originalFilename: 'c.jpg', ext: 'jpg');

        $this->importer($source)->import();

        return $source;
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

    private function reconciler(FakeLegacyImageSource $source): ImageReconciler
    {
        return new ImageReconciler(
            $source,
            $this->locator(),
            $this->derivativeLocator(),
            new LegacyDerivativeSelector,
            new ImageDerivativeService,
            'public',
        );
    }

    public function test_reconciliation_is_ok_right_after_a_clean_import(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();

        $report = $this->reconciler($source)->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
    }

    /**
     * The card's central requirement (E-07, "Готово, коли"): "звірка вміє
     * не зійтися: прибери один файл і покажи, що вона це бачить і називає
     * legacy_id." Three rows are imported, only the *middle* one's file is
     * removed — proving the check walks every row rather than stopping at
     * the first or trusting an aggregate COUNT.
     */
    public function test_reconciliation_catches_a_file_removed_after_import_and_names_its_legacy_id(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();

        $removed = CatalogueImage::where('legacy_id', 6001)->firstOrFail();
        Storage::disk('public')->delete($removed->path);

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok);

        $fileExistenceLine = collect($report->lines)->first(
            fn (string $line) => str_contains($line, 'рядків, чий файл дійсно існує на диску')
        );
        $this->assertNotNull($fileExistenceLine);
        $this->assertStringContainsString('legacy=3', $fileExistenceLine);
        $this->assertStringContainsString('app=2', $fileExistenceLine, 'exactly two of the three rows must still pass — the other two were not touched');

        $namedLine = collect($report->lines)->first(
            fn (string $line) => str_contains($line, 'файл відсутній на диску, legacy_id')
        );
        $this->assertNotNull($namedLine);
        $this->assertStringContainsString('6001', $namedLine);
        $this->assertStringNotContainsString('6000', $namedLine);
        $this->assertStringNotContainsString('6002', $namedLine);
    }

    public function test_reconciliation_catches_a_file_whose_size_changed_on_disk(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();

        $tampered = CatalogueImage::where('legacy_id', 6002)->firstOrFail();
        Storage::disk('public')->put($tampered->path, 'not the same bytes at all');

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok);
        $sizeLine = collect($report->lines)->first(
            fn (string $line) => str_contains($line, 'розмір файлу на диску не збігається з size')
        );
        $this->assertNotNull($sizeLine);
        $this->assertStringContainsString('6002', $sizeLine);
    }

    public function test_reconciliation_reports_the_six_products_without_any_legacy_row(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();
        // A second product with no image rows at all in the legacy fixture.
        $this->makeProduct(200);

        $report = $this->reconciler($source)->run();

        $line = collect($report->lines)->first(
            fn (string $line) => str_contains($line, 'товари без жодного рядка в легасі, legacy_id')
        );
        $this->assertNotNull($line);
        $this->assertStringContainsString('200', $line);
    }

    /**
     * E-08's central requirement, restated for a derivative-sourced row:
     * "звірка вміє не зійтися: прибери один файл-копію й покажи, що вона це
     * бачить і називає legacy_id." `checkFilesExistOnDisk()` is
     * source-agnostic (see `ImageReconciler`'s docblock), so this proves
     * that in practice rather than by inspection: a row imported with
     * `source = derivative` is checked exactly the same way as an
     * original-sourced one.
     */
    public function test_reconciliation_catches_a_derivative_sourced_copy_removed_after_import_and_names_its_legacy_id(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        // legacy_id 7000: no protected original, only a public copy.
        $this->putDerivativeFile(7000, 100, 'photo.750x0.jpg');

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 7000, productId: 100, sort: 0, width: 9999, height: 9999, size: 1, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $this->importer($source)->import();

        $image = CatalogueImage::where('legacy_id', 7000)->firstOrFail();
        $this->assertSame(CatalogueImage::SOURCE_DERIVATIVE, $image->source);
        Storage::disk('public')->delete($image->path);

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok);
        $namedLine = collect($report->lines)->first(
            fn (string $line) => str_contains($line, 'файл відсутній на диску, legacy_id')
        );
        $this->assertNotNull($namedLine);
        $this->assertStringContainsString('7000', $namedLine);
    }

    /**
     * E-08: `source` must be reported split by origin, rebuilt independently
     * of what `ImageImporter` wrote (same discipline as every other check
     * here) — one row resolves to an original, one to a copy.
     */
    public function test_reconciliation_counts_original_and_derivative_sources_separately(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $sizeA = $this->putLegacyFile(8000, 100, 'a.jpg');
        $this->putDerivativeFile(8001, 100, 'photo.750x0.jpg');

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 8000, productId: 100, sort: 0, width: 300, height: 200, size: $sizeA, filename: 'a', originalFilename: 'a.jpg', ext: 'jpg')
            ->addImage(id: 8001, productId: 100, sort: 1, width: 9999, height: 9999, size: 1, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $this->importer($source)->import();

        $report = $this->reconciler($source)->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $originalLine = collect($report->lines)->first(fn (string $l) => str_contains($l, "source='original'"));
        $derivativeLine = collect($report->lines)->first(fn (string $l) => str_contains($l, "source='derivative'"));
        $this->assertNotNull($originalLine);
        $this->assertNotNull($derivativeLine);
        $this->assertStringContainsString('legacy=1', $originalLine);
        $this->assertStringContainsString('app=1', $originalLine);
        $this->assertStringContainsString('legacy=1', $derivativeLine);
        $this->assertStringContainsString('app=1', $derivativeLine);
    }

    /**
     * E-09: GIF is now an accepted source, so a GIF-only row resolves like
     * any other and reconciliation stays green — same product shape E-08
     * measured against the real mirror 2026-09-25 (a product with one jpg
     * row and one GIF-only row), just no longer a "missing" outcome.
     */
    public function test_reconciliation_resolves_a_gif_only_row_alongside_a_jpg_row(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $sizeA = $this->putLegacyFile(8500, 100, 'a.jpg');
        $this->putGifOnlyDerivative(9000, 100, 'diagram.970.gif');

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 8500, productId: 100, sort: 0, width: 300, height: 200, size: $sizeA, filename: 'a', originalFilename: 'a.jpg', ext: 'jpg')
            ->addImage(id: 9000, productId: 100, sort: 1, width: 400, height: 300, size: 1, filename: 'diagram', originalFilename: 'diagram.gif', ext: 'gif');

        $this->importer($source)->import();

        $report = $this->reconciler($source)->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $countLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'джерела немає зовсім')
        );
        $this->assertNotNull($countLine);
        $this->assertStringContainsString(': 0', $countLine);

        $image = CatalogueImage::where('legacy_id', 9000)->firstOrFail();
        $this->assertSame(CatalogueImage::SOURCE_DERIVATIVE, $image->source);
        $this->assertSame('gif', $image->ext);
    }

    /**
     * E-09, "Готово, коли": "звірка вміє не зійтися на новому правилі:
     * тимчасово звузь список розширень і покажи, що пропущений рядок
     * названо за legacy_id, а не просто відсутній у підсумку." Imported
     * with the full (default) accepted-extension list, so the row really is
     * in `catalogue_images` — reconciled with a selector narrowed to
     * exclude gif, so the reconciler's own, independently-rebuilt
     * expectation drops it, producing a real mismatch that names the row,
     * not just a changed total.
     */
    public function test_reconciliation_fails_and_names_the_row_when_its_accepted_extensions_are_narrowed(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $sizeA = $this->putLegacyFile(8500, 100, 'a.jpg');
        $this->putGifOnlyDerivative(9000, 100, 'diagram.970.gif');

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 8500, productId: 100, sort: 0, width: 300, height: 200, size: $sizeA, filename: 'a', originalFilename: 'a.jpg', ext: 'jpg')
            ->addImage(id: 9000, productId: 100, sort: 1, width: 400, height: 300, size: 1, filename: 'diagram', originalFilename: 'diagram.gif', ext: 'gif');

        // Imported with the real, unnarrowed importer — legacy_id 9000
        // really does become a catalogue_images row.
        $this->importer($source)->import();
        $this->assertNotNull(CatalogueImage::where('legacy_id', 9000)->first());

        $narrowSelector = new LegacyDerivativeSelector(['jpg', 'jpeg', 'webp']);
        $reconciler = new ImageReconciler(
            $source,
            $this->locator(),
            $this->derivativeLocator(),
            $narrowSelector,
            new ImageDerivativeService,
            'public',
        );

        $report = $reconciler->run();

        $this->assertFalse($report->ok, implode("\n", $report->lines));

        // Not just a count off by one: the report names legacy_id 9000
        // specifically as the row with no (narrowed) source, with a reason.
        $idsLine = collect($report->lines)->first(fn (string $l) => str_starts_with(trim($l), 'legacy_id: 9000'));
        $this->assertNotNull($idsLine);
        $reasonLine = collect($report->lines)->first(fn (string $l) => str_contains($l, '9000: ') && str_contains($l, 'gif'));
        $this->assertNotNull($reasonLine, implode("\n", $report->lines));
    }

    /**
     * E-08's own goal statement: "Кожен товар із фотографіями в легасі має
     * їх і в нас." Unlike E-07, a product left with legacy rows but zero
     * resolvable sources must now fail reconciliation, not just be reported
     * — this is the check E-08 added in place of the old "Do not turn these
     * lines into checks" comment.
     */
    public function test_reconciliation_fails_when_a_product_is_left_with_no_resolvable_image_at_all(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        // The product's only legacy row has copies only in an unaccepted
        // format (E-09 accepts jpg/jpeg/webp/png/gif — bmp is not among
        // them) — no original, no usable copy, so the product ends up with
        // zero images at all.
        $this->putUnsupportedFormatDerivative(9001, 100, 'diagram.970.bmp');

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 9001, productId: 100, sort: 0, width: 400, height: 300, size: 1, filename: 'diagram', originalFilename: 'diagram.bmp', ext: 'bmp');

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok);
        $failingLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'жодного джерела (оригінал/копія) не знайдено')
        );
        $this->assertNotNull($failingLine);
        $this->assertStringContainsString('[MISMATCH]', $failingLine);
        $this->assertStringContainsString('legacy=0', $failingLine);
        $this->assertStringContainsString('app=1', $failingLine);
    }

    private function putGifOnlyDerivative(int $legacyId, int $productId, string $filename): void
    {
        $dir = "{$this->legacyPublicRoot}/xx/yy/{$productId}/images/{$legacyId}";
        mkdir($dir, 0777, true);
        $image = imagecreatetruecolor(400, 300);
        ob_start();
        imagegif($image);
        file_put_contents("{$dir}/{$filename}", ob_get_clean());
        imagedestroy($image);
    }

    /**
     * A copy whose extension is outside `LegacyDerivativeSelector`'s
     * accepted list regardless of content — the extension check runs before
     * any attempt to decode the file, so arbitrary bytes are enough.
     */
    private function putUnsupportedFormatDerivative(int $legacyId, int $productId, string $filename): void
    {
        $dir = "{$this->legacyPublicRoot}/xx/yy/{$productId}/images/{$legacyId}";
        mkdir($dir, 0777, true);
        file_put_contents("{$dir}/{$filename}", 'not a format LegacyDerivativeSelector accepts');
    }

    /**
     * Resolved by E-09 (docs/tasks/E-09-images-small-and-gif.md) — was an
     * open architectural question flagged by E-08 and left to the human
     * (CLAUDE.md: "наткнувся на архітектурну розвилку — зупинись і винеси
     * її власникові"), and the answer came back as this rule:
     * `ImageDerivativeService::applicableWidths()` now falls back to
     * `[$originalWidth]` when nothing in `WIDTHS` fits, instead of `[]`.
     * `legacy_id = 2716` ("ico_2layer.jpg", product 77, measured against the
     * real dev database 2026-09-25) is the row that first surfaced this —
     * its widest available copy is 80 px, narrower than every configured
     * target (160/400/800/1600) — and 13 more like it exist on the store
     * side once that catalogue is ported (measured 2026-09-25, see the
     * card). The reconciler now expects, and gets, one full AVIF/WebP/JPEG
     * set at 80 px for this row, so reconciliation passes.
     */
    public function test_a_row_narrower_than_the_smallest_configured_derivative_width_still_passes_the_derivative_check(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(2716, 100, 'ico_2layer.0x320.jpg', width: 80, height: 41);

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 2716, productId: 100, sort: 0, width: 9999, height: 9999, size: 1, filename: 'ico_2layer', originalFilename: 'ico_2layer.jpg', ext: 'jpg');

        $this->importer($source)->import();
        $image = CatalogueImage::where('legacy_id', 2716)->firstOrFail();
        $this->assertSame(80, $image->width, 'sanity check: the fixture really is narrower than the smallest configured width (160)');

        $service = new ImageDerivativeService;
        foreach (['avif', 'webp', 'jpeg'] as $format) {
            Storage::disk('public')->assertExists($service->derivativePath($image->path, 80, $format));
            Storage::disk('public')->assertMissing($service->derivativePath($image->path, 160, $format));
        }

        $report = $this->reconciler($source)->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $line = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'AVIF, WebP і JPEG принаймні в одній ширині')
        );
        $this->assertNotNull($line);
        $this->assertStringContainsString('[OK]', $line);
    }
}
