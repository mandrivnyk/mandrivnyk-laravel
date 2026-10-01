<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\ImageImporter;
use App\Modules\Rental\Etl\ImageReconciler;
use App\Modules\Rental\Etl\LegacyDerivativeSelector;
use App\Modules\Rental\Etl\LegacyImageDerivativeLocator;
use App\Modules\Rental\Etl\LegacyImageFileLocator;
use App\Modules\Rental\Images\GalleryEditor;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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

    /**
     * Real PNG bytes (`imagepng()`, not a JPEG saved under a `.png` name) —
     * needed for the E-10 "selector picked something other than the widest"
     * test below, where a `png`-narrowed `LegacyDerivativeSelector` must
     * accept this file by genuine content, not just by filename extension.
     */
    private function png(int $width = 400, int $height = 260): string
    {
        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 200, 90, 140);
        imagefill($image, 0, 0, $background);

        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function putPngDerivativeFile(int $legacyId, int $productId, string $filename, int $width = 400, int $height = 260): void
    {
        $dir = "{$this->legacyPublicRoot}/xx/yy/{$productId}/images/{$legacyId}";
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents("{$dir}/{$filename}", $this->png($width, $height));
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
            'is_rentable' => true,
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

    /**
     * P-28 (docs/tasks/P-28-gallery-editing.md), the card's own named risk,
     * quoted verbatim: "звірка... впаде на першому ж рядку без legacy_id...
     * Не тому, що щось зламалося, а тому, що вона писалася, коли всі рядки
     * приходили з ETL." Adds a row exactly the way the real "Зображення"
     * section's upload button does — `GalleryEditor::addImage()`, real
     * bytes, real derivatives generated — and asserts the *whole* report
     * stays green (the card's "Готово, коли": "звірка зелена після ручного
     * завантаження"), with the hand-added row counted and named rather than
     * silently swallowed.
     */
    public function test_reconciliation_stays_ok_after_a_hand_added_row_and_names_it(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();

        $product = CatalogueProduct::where('legacy_id', 100)->firstOrFail();
        (new GalleryEditor(new ImageDerivativeService, 'public'))
            ->addImage($product, UploadedFile::fake()->image('manual.jpg', 640, 480));

        $report = $this->reconciler($source)->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));

        $unownedLine = collect($report->lines)->first(
            fn (string $line) => str_contains($line, 'зображень поза ETL (legacy_id IS NULL')
        );
        $this->assertNotNull($unownedLine, implode("\n", $report->lines));
        $this->assertStringContainsString(': 1', $unownedLine);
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

    /**
     * E-10, docs/tasks/E-10-image-source-crosscheck.md: "тест: рядок, для
     * якого збережено вужчу копію, ніж є в теці, валить першу перевірку й
     * називає legacy_id." A normal derivative import picks the widest
     * accepted copy (750 px here); tampering `catalogue_images.width`
     * afterwards to a narrower value — bypassing `LegacyDerivativeSelector`
     * entirely, the same way a hypothetical selector bug would produce a
     * persisted value nothing at `resolve()` time would ever disagree
     * with — must still be caught, because `checkDerivativeSelection()`
     * re-decodes the copies directory itself rather than trusting
     * `$selection`.
     *
     * Direct tamper, so this alone does not prove `checkDerivativeSelection()`
     * catches anything `checkImageRows()`'s existing "width: значень
     * збігається" wouldn't already — that check also reads
     * `catalogue_images.width` and would flag 400 against the resolver's own
     * 750 just as loudly. See
     * `test_reconciliation_alone_catches_a_selector_that_picked_something_other_than_the_widest_accepted_copy()`
     * below for the shape that isolates the new check specifically.
     */
    public function test_reconciliation_catches_a_stored_width_narrower_than_the_widest_copy_in_the_directory(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(7100, 100, 'photo.750x0.jpg', width: 750, height: 500);

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 7100, productId: 100, sort: 0, width: 9999, height: 9999, size: 1, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $this->importer($source)->import();

        $image = CatalogueImage::where('legacy_id', 7100)->firstOrFail();
        $this->assertSame(750, $image->width, 'sanity check: the importer really did pick the 750px copy');

        // Simulate a selector bug producing a persisted width narrower than
        // what is really the widest accepted copy on disk — direct write to
        // the test database (mandrivnyk_app_test via artisan test), not the
        // dev database.
        $image->update(['width' => 400]);

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok, implode("\n", $report->lines));
        $checkLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'збережена ширина = максимальна серед прийнятних копій у теці')
        );
        $this->assertNotNull($checkLine);
        $this->assertStringContainsString('[MISMATCH]', $checkLine);

        $namedLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'не найширша, legacy_id')
        );
        $this->assertNotNull($namedLine);
        $this->assertStringContainsString('7100', $namedLine);
    }

    /**
     * E-10: "тест: рядок, чия ширина більша за записану в легасі, валить
     * другу." Legacy's own record of the vanished original (`row->width`,
     * `shop_product_images.width`) is set narrower than the copy actually
     * on disk — a shape that should never occur in real data (E-08 measured
     * all 514 real rows at `≤`), but the rule stays `≤` rather than
     * "trust whichever copy was widest," and this proves the check enforces
     * it rather than merely restating the selection.
     */
    public function test_reconciliation_catches_a_copy_wider_than_the_width_legacy_recorded_for_the_original(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(7200, 100, 'photo.750x0.jpg', width: 750, height: 500);

        $source = (new FakeLegacyImageSource)
            // Legacy claims the vanished original was only 500px wide, but
            // the surviving copy decodes to 750px.
            ->addImage(id: 7200, productId: 100, sort: 0, width: 500, height: 300, size: 1, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $this->importer($source)->import();

        $image = CatalogueImage::where('legacy_id', 7200)->firstOrFail();
        $this->assertSame(750, $image->width, 'sanity check: the copy really is wider than what legacy recorded for the original');

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok, implode("\n", $report->lines));
        $checkLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'ширина копії ≤ ширини, записаної легасі для оригіналу')
        );
        $this->assertNotNull($checkLine);
        $this->assertStringContainsString('[MISMATCH]', $checkLine);

        $namedLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'ширша за легасі-оригінал, legacy_id')
        );
        $this->assertNotNull($namedLine);
        $this->assertStringContainsString('7200', $namedLine);
    }

    /**
     * E-10, follow-up requested on review: the two tests above tamper
     * `catalogue_images.width` directly, which also flips
     * `checkImageRows()`'s pre-existing "width: значень збігається" check —
     * so they prove the new line appears, not that it catches something the
     * old one didn't. This test reproduces the shape the card actually
     * describes: `LegacyDerivativeSelector` itself picks something other
     * than the truly widest accepted copy, and every other check agrees
     * with that wrong pick because they all resolve through the same
     * selector instance.
     *
     * Mechanism: two real candidate files for one legacy image id — a
     * genuine 750px JPEG and a genuine 400px PNG (`png()`/`putPngDerivativeFile()`,
     * real `imagepng()` bytes, not a JPEG under a `.png` name, since
     * `getimagesize()` reads content, and a mismatch would make the fixture
     * dishonest about what it claims to prove). `ImageImporter` is given a
     * selector narrowed to `png` only (same mechanism as the existing E-09
     * "звузь список розширень" test) — under that narrower rule the 400px
     * PNG really is "the widest accepted copy," so the importer correctly
     * persists 400. The reconciler is built with the *same* narrowed
     * selector, so its own `resolve()` agrees: `checkImageRows()`'s width
     * check, driven by `$resolutions[...]['width']` from that same narrowed
     * selector, stays `[OK]`. Only `checkDerivativeSelection()` ignores the
     * injected selector for its independent re-decode
     * (`LegacyDerivativeSelector::DEFAULT_ACCEPTED_EXTENSIONS`, full list),
     * sees the 750px JPEG the narrowed rule was blind to, and is the one
     * check that goes red.
     */
    public function test_reconciliation_alone_catches_a_selector_that_picked_something_other_than_the_widest_accepted_copy(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(7300, 100, 'photo.750x0.jpg', width: 750, height: 500);
        $this->putPngDerivativeFile(7300, 100, 'photo.400x0.png', width: 400, height: 260);

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 7300, productId: 100, sort: 0, width: 9999, height: 9999, size: 1, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $narrowSelector = new LegacyDerivativeSelector(['png']);

        (new ImageImporter(
            $source,
            $this->locator(),
            $this->derivativeLocator(),
            $narrowSelector,
            new ImageDerivativeService,
            'public',
        ))->import();

        $image = CatalogueImage::where('legacy_id', 7300)->firstOrFail();
        $this->assertSame(CatalogueImage::SOURCE_DERIVATIVE, $image->source);
        $this->assertSame(400, $image->width, 'sanity check: under the png-narrowed rule, the importer really did pick the png, not the wider jpg');

        // Same narrowed selector injected into the reconciler — its own
        // resolve() agrees with what was persisted, so every check that
        // goes through $resolutions stays green except the one under test.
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

        $widthLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'width: значень збігається')
        );
        $this->assertNotNull($widthLine);
        $this->assertStringContainsString('[OK]', $widthLine, 'the pre-existing, selector-dependent width check must not be the one catching this — it agrees with the wrong pick');

        $selectionLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'збережена ширина = максимальна серед прийнятних копій у теці')
        );
        $this->assertNotNull($selectionLine);
        $this->assertStringContainsString('[MISMATCH]', $selectionLine);

        $namedLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'не найширша, legacy_id')
        );
        $this->assertNotNull($namedLine);
        $this->assertStringContainsString('7300', $namedLine);
    }

    /**
     * E-10, "Третя перевірка, додана після P-19": "тест: рядок, у якого
     * немає файлу найвужчої похідної, валить третю й називає legacy_id."
     *
     * This is the isolation shape requested on review, mirroring
     * `test_reconciliation_alone_catches_a_selector_that_picked_something_other_than_the_widest_accepted_copy()`
     * above: a normal derivative import (legacy_id 7400, 750px widest copy,
     * nothing tampered) passes every existing check, including
     * `checkDerivatives()`'s "AVIF, WebP і JPEG принаймні в одній ширині" —
     * the 400px derivative set is left untouched, so that check has a width
     * to point to and stays green. Only the file this row's *narrowest*
     * applicable width (160px) would need is removed, for one format only
     * (webp), which is enough to prove the new check inspects a specific
     * width rather than "any width, any format" like the old one.
     */
    public function test_reconciliation_catches_a_row_missing_its_narrowest_derivative_file(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(7400, 100, 'photo.750x0.jpg', width: 750, height: 500);

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 7400, productId: 100, sort: 0, width: 9999, height: 9999, size: 1, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $this->importer($source)->import();

        $image = CatalogueImage::where('legacy_id', 7400)->firstOrFail();
        $this->assertSame(750, $image->width, 'sanity check: the importer picked the 750px copy, same as the other derivative fixtures');

        $service = new ImageDerivativeService;
        $narrowestWebp = $service->derivativePath($image->path, 160, 'webp');
        // Sanity check: the narrowest derivative really was generated
        // before we remove it.
        Storage::disk('public')->assertExists($narrowestWebp);
        Storage::disk('public')->delete($narrowestWebp);

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok, implode("\n", $report->lines));

        // The pre-existing "some width" check never looks at 160px
        // specifically — the 400px derivative set is intact — so it stays
        // green even though the narrowest one is now incomplete.
        $anyWidthLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'AVIF, WebP і JPEG принаймні в одній ширині')
        );
        $this->assertNotNull($anyWidthLine);
        $this->assertStringContainsString('[OK]', $anyWidthLine, 'the old "some width" check must not be the one catching this — a wider set is still complete');

        $narrowestLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'файл найвужчої похідної в усіх трьох форматах')
        );
        $this->assertNotNull($narrowestLine);
        $this->assertStringContainsString('[MISMATCH]', $narrowestLine);

        $namedLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'без файлу найвужчої похідної, legacy_id')
        );
        $this->assertNotNull($namedLine);
        $this->assertStringContainsString('7400', $namedLine);

        $formatLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'формат webp відсутній для найвужчої похідної')
        );
        $this->assertNotNull($formatLine);
        $this->assertStringContainsString('7400', $formatLine);
    }

    /**
     * E-10 review request: prove the third check by itself, isolated from
     * the two `checkDerivativeSelection()` checks the card added just
     * before it — same reasoning as
     * `test_reconciliation_alone_catches_a_selector_that_picked_something_other_than_the_widest_accepted_copy()`,
     * transplanted to this check instead. A clean derivative import (widest
     * copy really is 750px, legacy's own recorded width for the vanished
     * original is wider still, so both `checkDerivativeSelection()` lines
     * agree) with only the narrowest derivative file removed afterwards:
     * both of those lines stay `[OK]`, only the new one goes red.
     */
    public function test_narrowest_derivative_check_alone_catches_the_missing_file_while_selection_checks_stay_ok(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(7500, 100, 'photo.750x0.jpg', width: 750, height: 500);

        $source = (new FakeLegacyImageSource)
            ->addImage(id: 7500, productId: 100, sort: 0, width: 9999, height: 9999, size: 1, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');

        $this->importer($source)->import();

        $image = CatalogueImage::where('legacy_id', 7500)->firstOrFail();
        $this->assertSame(750, $image->width, 'sanity check: nothing tampered — the importer picked the genuinely widest copy');

        $service = new ImageDerivativeService;
        Storage::disk('public')->delete($service->derivativePath($image->path, 160, 'avif'));

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok, implode("\n", $report->lines));

        $widestLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'збережена ширина = максимальна серед прийнятних копій у теці')
        );
        $this->assertNotNull($widestLine);
        $this->assertStringContainsString('[OK]', $widestLine, 'the widest-copy-selection check never touches derivative files on disk, so it must not be the one failing here');

        $withinLegacyLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'ширина копії ≤ ширини, записаної легасі для оригіналу')
        );
        $this->assertNotNull($withinLegacyLine);
        $this->assertStringContainsString('[OK]', $withinLegacyLine, 'same reasoning — nothing about legacy-recorded width changed');

        $narrowestLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'файл найвужчої похідної в усіх трьох форматах')
        );
        $this->assertNotNull($narrowestLine);
        $this->assertStringContainsString('[MISMATCH]', $narrowestLine);

        $namedLine = collect($report->lines)->first(
            fn (string $l) => str_contains($l, 'без файлу найвужчої похідної, legacy_id')
        );
        $this->assertNotNull($namedLine);
        $this->assertStringContainsString('7500', $namedLine);
    }

    /**
     * @return string the "removed by hand" line of the report
     */
    private function deliberateLine(\App\Modules\Rental\Etl\ReconciliationReport $report): string
    {
        return (string) collect($report->lines)->first(fn (string $l) => str_contains($l, 'Видалено вручну'));
    }

    /**
     * P-48: a photo removed through the gallery (row + every file) is a
     * deliberate removal — named as a number, not a failure.
     */
    public function test_a_photo_removed_through_the_gallery_is_counted_and_does_not_fail(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();

        $image = CatalogueImage::where('legacy_id', 6001)->firstOrFail();
        (new GalleryEditor(new ImageDerivativeService, 'public'))->deleteImage($image);

        $report = $this->reconciler($source)->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $this->assertStringContainsString('Видалено вручну (є слід у catalogue_image_removals, рядка немає): 1', $this->deliberateLine($report));
        $this->assertStringContainsString('6001', $this->deliberateLine($report));
    }

    public function test_a_derivative_sourced_photo_removed_through_the_gallery_is_counted_too(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(7700, 100, 'photo.750x0.jpg', 750, 500);
        $source = (new FakeLegacyImageSource)
            ->addImage(id: 7700, productId: 100, sort: 0, width: 750, height: 500, size: 1, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');
        $this->importer($source)->import();

        $image = CatalogueImage::where('legacy_id', 7700)->firstOrFail();
        $this->assertSame('catalogue/'.$image->catalogue_product_id.'/7700.photo.750x0.jpg', $image->path, 'sanity: the importer names the copy the way the reconciler rebuilds it');
        (new GalleryEditor(new ImageDerivativeService, 'public'))->deleteImage($image);

        $report = $this->reconciler($source)->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $this->assertStringContainsString(': 1', $this->deliberateLine($report));
    }

    /**
     * The other half of the path-rebuild proof for copy-sourced rows: the row
     * vanishes, the files lie where `ImageImporter` put them — the rebuilt
     * path must find them, or this would read as deliberate and stay green.
     */
    public function test_a_derivative_sourced_row_lost_with_its_files_on_disk_fails(): void
    {
        Storage::fake('public');
        $this->makeProduct(100);
        $this->putDerivativeFile(7700, 100, 'photo.750x0.jpg', 750, 500);
        $source = (new FakeLegacyImageSource)
            ->addImage(id: 7700, productId: 100, sort: 0, width: 750, height: 500, size: 1, filename: 'photo', originalFilename: 'photo.jpg', ext: 'jpg');
        $this->importer($source)->import();

        CatalogueImage::where('legacy_id', 7700)->delete();

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString(': 0', $this->deliberateLine($report));
    }

    /**
     * The row is gone but its files are still there: nobody erased it on
     * purpose, so the reconciliation must stay red.
     */
    public function test_a_missing_row_whose_files_still_lie_on_disk_fails(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();

        CatalogueImage::where('legacy_id', 6001)->delete();

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString(': 0', $this->deliberateLine($report));
        $countLine = collect($report->lines)->first(fn (string $l) => str_contains($l, 'catalogue_images (COUNT)'));
        $this->assertStringContainsString('[MISMATCH]', $countLine);
        $this->assertStringContainsString('legacy=3', $countLine);
        $this->assertStringContainsString('app=2', $countLine);
    }

    /**
     * Mass loss: every row gone, files untouched — still red. This is what
     * the card must not trade away.
     */
    public function test_mass_row_loss_with_files_on_disk_still_fails(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();

        CatalogueImage::whereNotNull('legacy_id')->delete();

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString(': 0', $this->deliberateLine($report));
    }

    /**
     * One removed on purpose, one lost: the deliberate one is counted, the
     * lost one still fails.
     */
    public function test_a_deliberate_removal_does_not_mask_a_loss_next_to_it(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();

        (new GalleryEditor(new ImageDerivativeService, 'public'))
            ->deleteImage(CatalogueImage::where('legacy_id', 6000)->firstOrFail());
        CatalogueImage::where('legacy_id', 6002)->delete();

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString(': 1', $this->deliberateLine($report));
        $this->assertStringContainsString('6000', $this->deliberateLine($report));
        $this->assertStringNotContainsString('6002', $this->deliberateLine($report));
    }

    /**
     * P-52: the reconciliation reads the trace, not the disk. A row lost
     * together with every one of its files, with no trace, is a loss and
     * fails. (Under P-48 this read as a deliberate removal.)
     */
    public function test_a_row_lost_together_with_its_files_and_no_trace_fails(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();

        $image = CatalogueImage::where('legacy_id', 6001)->firstOrFail();
        $candidates = array_merge([$image->path], (new ImageDerivativeService)->possibleDerivativePaths($image->path, $image->width));
        $image->delete();
        foreach ($candidates as $path) {
            Storage::disk('public')->delete($path);
        }
        $this->assertSame(0, \DB::table('catalogue_image_removals')->count(), 'sanity: nothing deleted through the gallery');

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok, implode("\n", $report->lines));
        $this->assertStringContainsString(': 0', $this->deliberateLine($report));
        $countLine = collect($report->lines)->first(fn (string $l) => str_contains($l, 'catalogue_images (COUNT)'));
        $this->assertStringContainsString('[MISMATCH]', $countLine);
    }

    /**
     * The trace alone is what makes a missing row deliberate: files still on
     * disk do not change that (the disk plays no part any more).
     */
    public function test_a_traced_row_is_deliberate_whatever_the_disk_holds(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();

        CatalogueImage::where('legacy_id', 6001)->delete();
        \App\Modules\Rental\Models\CatalogueImageRemoval::create(['source' => 'product', 'legacy_id' => 6001, 'removed_at' => now()]);

        $report = $this->reconciler($source)->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $this->assertStringContainsString(': 1', $this->deliberateLine($report));
        $this->assertStringContainsString('6001', $this->deliberateLine($report));
    }

    /** P-56: a category trace with the same legacy_id does not make a lost product row look deliberate. */
    public function test_a_category_trace_does_not_excuse_a_missing_product_row(): void
    {
        Storage::fake('public');
        $source = $this->importThreeImages();

        CatalogueImage::where('legacy_id', 6001)->delete();
        \App\Modules\Rental\Models\CatalogueImageRemoval::create(['source' => 'category', 'legacy_id' => 6001, 'removed_at' => now()]);

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok, 'the loss must still be a failure');
    }
}
