<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Etl\ImageImporter;
use App\Modules\Rental\Etl\ImageReconciler;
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
 * docs/tasks/E-07-product-images-etl.md, "Готово, коли" — in particular the
 * card's головний criterion: the reconciler must catch a file removed from
 * disk and name its `legacy_id`, and it must do so by checking every row,
 * not a sample. Fixtures only (CLAUDE.md: "Тести не ходять у легасі-базу").
 */
class ImageReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private string $legacyRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->legacyRoot = sys_get_temp_dir().'/e07-reconciler-'.Str::random(12);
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

    private function locator(): LegacyImageFileLocator
    {
        return new LegacyImageFileLocator($this->legacyRoot);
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

        (new ImageImporter($source, $this->locator(), new ImageDerivativeService, 'public'))->import();

        return $source;
    }

    private function reconciler(FakeLegacyImageSource $source): ImageReconciler
    {
        return new ImageReconciler($source, $this->locator(), new ImageDerivativeService, 'public');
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
}
