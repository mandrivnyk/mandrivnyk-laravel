<?php

namespace Tests\Feature\Rental\Etl;

use App\Modules\Rental\Enums\ImageSource;
use App\Modules\Rental\Etl\CategoryImageImporter;
use App\Modules\Rental\Etl\CategoryImageReconciler;
use App\Modules\Rental\Etl\LegacyCategoryImageFiles;
use App\Modules\Rental\Etl\RepairServiceCategory;
use App\Modules\Rental\Images\CategoryImageEditor;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Images\ImageFileStore;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueImageRemoval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\Rental\FakeLegacyCategoryImageSource;
use Tests\TestCase;

/**
 * P-51, docs/tasks/P-51-category-image.md. Fixtures only: a temp directory
 * stands in for `wa-data`, `Storage::fake('public')` for our disk.
 */
class CategoryImageImporterTest extends TestCase
{
    use RefreshDatabase;

    private string $waData;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->waData = sys_get_temp_dir().'/p51-wadata-'.Str::random(12);
        mkdir($this->waData, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->waData);
        parent::tearDown();
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item !== '.' && $item !== '..') {
                is_dir("{$dir}/{$item}") ? $this->removeDirectory("{$dir}/{$item}") : unlink("{$dir}/{$item}");
            }
        }
        rmdir($dir);
    }

    private function jpeg(int $width, int $height = 100): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 90, 140, 200));
        ob_start();
        imagejpeg($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function putFile(string $tree, int $categoryId, int $rowId, string $bytes): void
    {
        $dir = "{$this->waData}/{$tree}/shop/wmimageincatPlugin/categories/{$categoryId}";
        @mkdir($dir, 0777, true);
        file_put_contents("{$dir}/image_{$rowId}.jpg", $bytes);
    }

    private function category(int $legacyId): CatalogueCategory
    {
        return CatalogueCategory::create(['slug' => "cat-{$legacyId}", 'sort' => 0, 'is_active' => true, 'legacy_id' => $legacyId]);
    }

    private function importer(FakeLegacyCategoryImageSource $source): CategoryImageImporter
    {
        return new CategoryImageImporter($source, new LegacyCategoryImageFiles($this->waData), new ImageDerivativeService);
    }

    private function reconciler(FakeLegacyCategoryImageSource $source): CategoryImageReconciler
    {
        return new CategoryImageReconciler($source, new LegacyCategoryImageFiles($this->waData), new ImageDerivativeService);
    }

    public function test_an_original_is_imported_with_measured_size_and_derivatives(): void
    {
        $this->category(40);
        $bytes = $this->jpeg(500, 300);
        $this->putFile('protected', 40, 104, $bytes);
        $this->putFile('public', 40, 104, $this->jpeg(200, 120));

        // The legacy row lies about size and width; the file is what counts.
        $source = (new FakeLegacyCategoryImageSource)->addRow(104, 40, 'Прокат палаток.jpg', 'jpg', 999, 999, 12345);
        $summary = $this->importer($source)->import();

        $image = CatalogueCategoryImage::where('legacy_id', 104)->firstOrFail();
        $this->assertSame(1, $summary->fromOriginal);
        $this->assertSame('original', $image->source);
        $this->assertSame(500, $image->width);
        $this->assertSame(300, $image->height);
        $this->assertSame(strlen($bytes), $image->size);
        $this->assertSame('Прокат палаток.jpg', $image->original_filename);
        $this->assertSame(CatalogueCategory::where('legacy_id', 40)->value('id'), $image->catalogue_category_id);
        Storage::disk('public')->assertExists($image->path);
        $this->assertSame($bytes, Storage::disk('public')->get($image->path));
        $this->assertTrue(Storage::disk('public')->exists((new ImageDerivativeService)->derivativePath($image->path, 400, 'webp')));
    }

    public function test_a_lost_original_falls_back_to_the_public_copy_marked_as_derivative(): void
    {
        $this->category(41);
        $this->putFile('public', 41, 23, $this->jpeg(200, 91));

        $source = (new FakeLegacyCategoryImageSource)->addRow(23, 41, 'palatki.jpg', 'jpg', 800, 600, 99999);
        $summary = $this->importer($source)->import();

        $image = CatalogueCategoryImage::where('legacy_id', 23)->firstOrFail();
        $this->assertSame(1, $summary->fromDerivative);
        $this->assertSame('derivative', $image->source);
        $this->assertSame(200, $image->width);
        $this->assertSame(91, $image->height);
        $this->assertStringContainsString('derivative-', $image->path);
        Storage::disk('public')->assertExists($image->path);
        // 200 px source: only the 160 target fits, three formats.
        $this->assertTrue(Storage::disk('public')->exists((new ImageDerivativeService)->derivativePath($image->path, 160, 'avif')));
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->category(40);
        $this->category(41);
        $this->putFile('protected', 40, 104, $this->jpeg(500, 300));
        $this->putFile('public', 41, 23, $this->jpeg(200, 91));
        $source = (new FakeLegacyCategoryImageSource)->addRow(104, 40, 'a.jpg')->addRow(23, 41, 'b.jpg');

        $this->importer($source)->import();
        $rows = CatalogueCategoryImage::orderBy('id')->get(['id', 'legacy_id', 'path', 'width', 'height', 'size', 'source', 'updated_at'])->toArray();
        $files = Storage::disk('public')->allFiles();
        sort($files);

        $second = $this->importer($source)->import();

        $this->assertSame($rows, CatalogueCategoryImage::orderBy('id')->get(['id', 'legacy_id', 'path', 'width', 'height', 'size', 'source', 'updated_at'])->toArray());
        $after = Storage::disk('public')->allFiles();
        sort($after);
        $this->assertSame($files, $after);
        $this->assertSame(0, $second->filesCopied);
        $this->assertSame(0, $second->derivativesGenerated);
        $this->assertSame(2, $second->withDerivativesAlreadyPresent);
        $this->assertSame(2, CatalogueCategoryImage::count());
    }

    public function test_a_row_with_no_file_anywhere_is_not_imported_and_is_named(): void
    {
        $this->category(40);
        $source = (new FakeLegacyCategoryImageSource)->addRow(7, 40, 'gone.jpg');

        $summary = $this->importer($source)->import();

        $this->assertSame(0, CatalogueCategoryImage::count());
        $this->assertSame([7], array_keys($summary->skippedNoFile));
        $this->assertStringContainsString('файла немає', $summary->skippedNoFile[7]);
    }

    public function test_a_category_without_a_legacy_row_gets_no_image(): void
    {
        $this->category(40);
        $this->category(42);
        $this->putFile('protected', 40, 104, $this->jpeg(300));

        $this->importer((new FakeLegacyCategoryImageSource)->addRow(104, 40, 'a.jpg'))->import();

        $this->assertNull(CatalogueCategory::where('legacy_id', 42)->firstOrFail()->image);
        $this->assertNotNull(CatalogueCategory::where('legacy_id', 40)->firstOrFail()->image);
    }

    public function test_an_original_that_appears_later_replaces_the_copy(): void
    {
        $this->category(41);
        $this->putFile('public', 41, 23, $this->jpeg(200, 91));
        $source = (new FakeLegacyCategoryImageSource)->addRow(23, 41, 'b.jpg');
        $this->importer($source)->import();

        $this->putFile('protected', 41, 23, $this->jpeg(600, 300));
        $this->importer($source)->import();

        $image = CatalogueCategoryImage::where('legacy_id', 23)->firstOrFail();
        $this->assertSame('original', $image->source);
        $this->assertSame(600, $image->width);
        $this->assertSame(1, CatalogueCategoryImage::count());
    }

    public function test_two_legacy_rows_for_one_category_stop_the_import(): void
    {
        $this->category(40);
        $source = (new FakeLegacyCategoryImageSource)->addRow(1, 40, 'a.jpg')->addRow(2, 40, 'b.jpg');

        $this->expectException(RuntimeException::class);
        $this->importer($source)->import();
    }

    public function test_the_reconciliation_matches_and_names_the_rows_out_of_scope(): void
    {
        $this->category(40);
        $this->category(41);
        $this->putFile('protected', 40, 104, $this->jpeg(500, 300));
        $this->putFile('public', 41, 23, $this->jpeg(200, 91));
        $source = (new FakeLegacyCategoryImageSource)->addRow(104, 40, 'Ñandú.jpg')->addRow(23, 41, 'b.jpg')->addOutOfScopeRows(20);
        $this->importer($source)->import();

        $report = $this->reconciler($source)->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $text = implode("\n", $report->lines);
        $this->assertStringContainsString('Поза скоупом (категорії, яких ми не переносимо): 20; у скоупі: 2; усього в легасі: 22. Це не втрата.', $text);
        $this->assertStringContainsString('[OK] зображень категорій у скоупі, з файлом: legacy=2 app=2', $text);
    }

    public function test_the_reconciliation_catches_a_diacritic_only_difference_in_file_name(): void
    {
        $this->category(40);
        $this->putFile('protected', 40, 104, $this->jpeg(500, 300));
        $source = (new FakeLegacyCategoryImageSource)->addRow(104, 40, 'Ñandú.jpg');
        $this->importer($source)->import();
        CatalogueCategoryImage::where('legacy_id', 104)->update(['original_filename' => 'Nandu.jpg']);

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] рядків без розбіжності: file_name', implode("\n", $report->lines));
    }

    public function test_the_reconciliation_names_a_missing_file_and_a_missing_row(): void
    {
        $this->category(40);
        $this->category(41);
        $this->putFile('protected', 40, 104, $this->jpeg(500, 300));
        $this->putFile('protected', 41, 105, $this->jpeg(500, 300));
        $source = (new FakeLegacyCategoryImageSource)->addRow(104, 40, 'a.jpg')->addRow(105, 41, 'b.jpg');
        $this->importer($source)->import();

        Storage::disk('public')->delete(CatalogueCategoryImage::where('legacy_id', 104)->value('path'));
        CatalogueCategoryImage::where('legacy_id', 105)->delete();

        $report = $this->reconciler($source)->run();
        $text = implode("\n", $report->lines);

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] зображень категорій у скоупі, з файлом: legacy=2 app=1', $text);
        $this->assertStringContainsString('[MISMATCH] рядків без розбіжності: файла немає на диску', $text);
        $this->assertStringContainsString('розбіжність, legacy_id: 104', $text);
        $this->assertStringContainsString('[MISMATCH] рядків без розбіжності: відсутній рядок', $text);
    }

    // ---- P-57: hand-edited pictures against the import and the check ----

    private function editor(): CategoryImageEditor
    {
        return new CategoryImageEditor(
            new ImageFileStore(new ImageDerivativeService, 'public'),
        );
    }

    public function test_a_second_run_does_not_bring_back_a_picture_a_human_removed(): void
    {
        $this->category(40);
        $this->putFile('protected', 40, 104, $this->jpeg(500, 300));
        $source = (new FakeLegacyCategoryImageSource)->addRow(104, 40, 'a.jpg');
        $this->importer($source)->import();

        $this->editor()->delete(CatalogueCategoryImage::where('legacy_id', 104)->firstOrFail());
        $summary = $this->importer($source)->import();

        $this->assertSame(0, CatalogueCategoryImage::count());
        $this->assertSame([104], $summary->skippedRemovedLegacyIds);
        $this->assertSame(0, $summary->imported);
    }

    public function test_a_removal_traced_for_a_product_does_not_block_a_category_row_with_the_same_id(): void
    {
        $this->category(40);
        $this->putFile('protected', 40, 104, $this->jpeg(500, 300));
        CatalogueImageRemoval::create([
            'source' => ImageSource::Product, 'legacy_id' => 104, 'removed_at' => now(),
        ]);

        $this->importer((new FakeLegacyCategoryImageSource)->addRow(104, 40, 'a.jpg'))->import();

        $this->assertSame(1, CatalogueCategoryImage::count());
    }

    public function test_the_reconciliation_names_a_deliberate_removal_and_stays_green(): void
    {
        $this->category(40);
        $this->category(41);
        $this->putFile('protected', 40, 104, $this->jpeg(500, 300));
        $this->putFile('protected', 41, 105, $this->jpeg(500, 300));
        $source = (new FakeLegacyCategoryImageSource)->addRow(104, 40, 'a.jpg')->addRow(105, 41, 'b.jpg');
        $this->importer($source)->import();
        $this->editor()->delete(CatalogueCategoryImage::where('legacy_id', 104)->firstOrFail());

        $report = $this->reconciler($source)->run();

        $this->assertTrue($report->ok, implode("\n", $report->lines));
        $this->assertStringContainsString('Свідомо видалені вручну (є слід, не втрата): 1, legacy_id: 104', implode("\n", $report->lines));
    }

    public function test_a_removal_without_a_trace_is_still_a_loss(): void
    {
        $this->category(40);
        $this->putFile('protected', 40, 104, $this->jpeg(500, 300));
        $source = (new FakeLegacyCategoryImageSource)->addRow(104, 40, 'a.jpg');
        $this->importer($source)->import();
        CatalogueCategoryImage::where('legacy_id', 104)->delete();

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] зображень категорій у скоупі, з файлом: legacy=1 app=0', implode("\n", $report->lines));
    }

    public function test_the_reconciliation_stays_green_after_a_hand_upload_and_names_it(): void
    {
        $this->category(40);
        $handMade = CatalogueCategory::create(['slug' => 'hand-made', 'sort' => 1, 'is_active' => true]);
        $other = CatalogueCategory::create(['slug' => 'hand-made-2', 'sort' => 2, 'is_active' => true]);
        $this->putFile('protected', 40, 104, $this->jpeg(500, 300));
        $source = (new FakeLegacyCategoryImageSource)->addRow(104, 40, 'a.jpg');
        $this->importer($source)->import();
        $this->editor()->upload($handMade, UploadedFile::fake()->image('mine.jpg', 300, 200));
        $this->editor()->upload($other, UploadedFile::fake()->image('mine2.jpg', 300, 200));

        $report = $this->reconciler($source)->run();
        $text = implode("\n", $report->lines);

        $this->assertTrue($report->ok, $text);
        $this->assertStringContainsString('[OK] зображень категорій у скоупі, з файлом: legacy=1 app=1', $text);
        $this->assertStringContainsString('зображень категорій поза ETL (legacy_id IS NULL, додані вручну): 2', $text);
    }

    public function test_a_legacy_row_for_a_category_that_already_has_a_hand_made_picture_is_named_not_imported(): void
    {
        $category = $this->category(40);
        $this->putFile('protected', 40, 104, $this->jpeg(500, 300));
        $mine = $this->editor()->upload($category, UploadedFile::fake()->image('mine.jpg', 300, 200));

        $summary = $this->importer((new FakeLegacyCategoryImageSource)->addRow(104, 40, 'a.jpg'))->import();

        $this->assertSame([104], $summary->skippedOccupiedLegacyIds);
        $this->assertSame([$mine->id], CatalogueCategoryImage::pluck('id')->all());
    }

    /**
     * P-462: the hand-made repair category (legacy_id NULL, P-311) gets the picture of its legacy
     * twin 58, resolved by slug, and stays outside the ETL's ownership.
     */
    private function repairCategory(): int
    {
        RepairServiceCategory::create();

        return RepairServiceCategory::localId();
    }

    public function test_the_hand_made_repair_category_gets_the_picture_of_its_legacy_twin(): void
    {
        $repairId = $this->repairCategory();
        $this->category(40);
        $this->putFile('public', 58, 57, $this->jpeg(200, 200));
        $this->putFile('protected', 40, 104, $this->jpeg(300));
        $source = (new FakeLegacyCategoryImageSource)->addRow(57, RepairServiceCategory::LEGACY_ID, 'prokat-remont.jpg', 'jpg', 2000, 1000)->addRow(104, 40, 'a.jpg');

        $summary = $this->importer($source)->import();

        $this->assertSame(2, $summary->imported);
        $image = CatalogueCategoryImage::where('catalogue_category_id', $repairId)->firstOrFail();
        $this->assertSame(57, (int) $image->legacy_id);
        $this->assertSame('derivative', $image->source);
        $this->assertSame(200, (int) $image->width);
        $this->assertNull(CatalogueCategory::findOrFail($repairId)->legacy_id, 'the row must not become owned by the ETL');
    }

    public function test_the_repair_picture_import_is_idempotent_and_the_reconciliation_is_green(): void
    {
        $this->repairCategory();
        $this->putFile('public', 58, 57, $this->jpeg(200, 200));
        $source = (new FakeLegacyCategoryImageSource)->addRow(57, 58, 'prokat-remont.jpg', 'jpg', 2000, 1000);
        $this->importer($source)->import();
        $before = CatalogueCategoryImage::count();

        $second = $this->importer($source)->import();

        $this->assertSame($before, CatalogueCategoryImage::count());
        $this->assertSame(1, $before);
        $this->assertSame(0, $second->filesCopied);
        $report = $this->reconciler($source)->run();
        $this->assertTrue($report->ok, implode("\n", $report->lines));
    }

    public function test_a_legacy_58_row_without_the_repair_category_is_named_not_imported(): void
    {
        $this->putFile('public', 58, 57, $this->jpeg(200, 200));
        $source = (new FakeLegacyCategoryImageSource)->addRow(57, 58, 'prokat-remont.jpg');

        $summary = $this->importer($source)->import();

        $this->assertSame([57], $summary->skippedNoCategory);
        $this->assertSame(0, CatalogueCategoryImage::count());
    }

    /**
     * P-462, found at the merge and not by the card: the scope holds legacy 58 whether our row
     * exists or not, so a restore that imports the pictures BEFORE `repair-category:seed` leaves
     * 44 rows in scope and 43 imported - and THIS check is what says so. That is why the recipe
     * in CLAUDE.md now seeds the category before the category images.
     */
    public function test_the_reconciliation_is_red_while_the_repair_category_is_not_seeded_yet(): void
    {
        $this->category(40);
        $this->putFile('protected', 40, 104, $this->jpeg(300));
        $this->putFile('public', 58, 57, $this->jpeg(200, 200));
        $source = (new FakeLegacyCategoryImageSource)->addRow(104, 40, 'a.jpg')->addRow(57, RepairServiceCategory::LEGACY_ID, 'prokat-remont.jpg', 'jpg', 2000, 1000);

        $summary = $this->importer($source)->import();
        $report = $this->reconciler($source)->run();

        $this->assertSame([57], $summary->skippedNoCategory);
        $this->assertFalse($report->ok, 'the picture of 58 has nowhere to go yet, and the count must say so');
    }

    public function test_the_reconciliation_still_catches_the_repair_picture_on_a_wrong_category(): void
    {
        $repairId = $this->repairCategory();
        $other = $this->category(40);
        $this->putFile('public', 58, 57, $this->jpeg(200, 200));
        $source = (new FakeLegacyCategoryImageSource)->addRow(57, 58, 'prokat-remont.jpg');
        $this->importer($source)->import();
        CatalogueCategoryImage::where('catalogue_category_id', $repairId)->update(['catalogue_category_id' => $other->id]);

        $report = $this->reconciler($source)->run();

        $this->assertFalse($report->ok);
    }
}
