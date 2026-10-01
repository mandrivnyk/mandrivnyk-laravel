<?php

namespace Tests\Feature\Rental\Images;

use App\Modules\Rental\Enums\ImageSource;
use App\Modules\Rental\Images\CategoryImageEditor;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Images\ImageFileStore;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueImageRemoval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

/**
 * P-57, docs/tasks/P-57-category-image-editing.md: upload, replace and remove
 * for a category's one picture, at the domain level. The Filament wiring is in
 * `CatalogueCategoryImageEditingTest`; the re-import and the check against
 * legacy are in `CategoryImageImporterTest`.
 */
class CategoryImageEditorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function editor(): CategoryImageEditor
    {
        return new CategoryImageEditor(new ImageFileStore(new ImageDerivativeService, 'public'));
    }

    private function category(?int $legacyId = null): CatalogueCategory
    {
        static $n = 0;
        $n++;

        return CatalogueCategory::create(['slug' => "editor-cat-{$n}", 'sort' => $n, 'is_active' => true, 'legacy_id' => $legacyId]);
    }

    private function derivativePaths(string $path): array
    {
        $service = new ImageDerivativeService;
        $paths = [];
        foreach ($service->applicableWidths(800) as $width) {
            foreach (array_keys(ImageDerivativeService::FORMATS) as $format) {
                $paths[] = $service->derivativePath($path, $width, $format);
            }
        }

        return $paths;
    }

    public function test_uploading_stores_a_measured_original_with_derivatives_and_no_legacy_id(): void
    {
        $category = $this->category();

        $image = $this->editor()->upload($category, UploadedFile::fake()->image('Палатки.jpg', 800, 600));

        $this->assertNull($image->legacy_id);
        $this->assertSame($category->id, $image->catalogue_category_id);
        $this->assertSame(CatalogueCategoryImage::SOURCE_ORIGINAL, $image->source);
        $this->assertSame(800, $image->width);
        $this->assertSame(600, $image->height);
        $this->assertSame('Палатки.jpg', $image->original_filename);
        $this->assertStringStartsWith("catalogue/categories/{$category->id}/{$image->id}-", $image->path);
        Storage::disk('public')->assertExists($image->path);
        $this->assertSame(Storage::disk('public')->size($image->path), $image->size);
        foreach ($this->derivativePaths($image->path) as $path) {
            Storage::disk('public')->assertExists($path);
        }
    }

    public function test_a_second_upload_for_the_same_category_is_refused(): void
    {
        $category = $this->category();
        $this->editor()->upload($category, UploadedFile::fake()->image('a.jpg', 300, 200));

        $this->expectException(LogicException::class);
        $this->editor()->upload($category, UploadedFile::fake()->image('b.jpg', 300, 200));
    }

    public function test_replacing_a_lost_original_copy_makes_it_original_and_regenerates_derivatives(): void
    {
        $category = $this->category(40);
        $image = CatalogueCategoryImage::create([
            'catalogue_category_id' => $category->id,
            'path' => "catalogue/categories/{$category->id}/derivative-old.jpg",
            'original_filename' => 'old.jpg',
            'ext' => 'jpg',
            'width' => 200,
            'height' => 100,
            'size' => 5,
            'source' => CatalogueCategoryImage::SOURCE_DERIVATIVE,
            'legacy_id' => 104,
        ]);
        Storage::disk('public')->put($image->path, 'stale-copy');
        $id = $image->id;

        $replaced = $this->editor()->replace($image, UploadedFile::fake()->image('new.jpg', 800, 600));

        $this->assertSame($id, $replaced->id, 'same row');
        $this->assertSame(1, CatalogueCategoryImage::count());
        $this->assertSame(CatalogueCategoryImage::SOURCE_ORIGINAL, $replaced->fresh()->source);
        $this->assertSame(800, $replaced->width);
        $this->assertNotSame("catalogue/categories/{$category->id}/derivative-old.jpg", $replaced->path);
        Storage::disk('public')->assertExists($replaced->path);
        foreach ($this->derivativePaths($replaced->path) as $path) {
            Storage::disk('public')->assertExists($path);
        }
    }

    public function test_deleting_removes_the_row_and_every_file_and_writes_a_category_trace(): void
    {
        $category = $this->category(40);
        $image = $this->editor()->upload($category, UploadedFile::fake()->image('a.jpg', 800, 600));
        $image->update(['legacy_id' => 104]);
        $files = array_merge([$image->path], $this->derivativePaths($image->path));

        $this->editor()->delete($image);

        $this->assertSame(0, CatalogueCategoryImage::count());
        foreach ($files as $path) {
            Storage::disk('public')->assertMissing($path);
        }
        $trace = CatalogueImageRemoval::firstOrFail();
        $this->assertSame(ImageSource::Category, $trace->source);
        $this->assertSame(104, $trace->legacy_id);
    }

    public function test_deleting_a_hand_made_picture_leaves_no_trace(): void
    {
        $image = $this->editor()->upload($this->category(), UploadedFile::fake()->image('a.jpg', 300, 200));

        $this->editor()->delete($image);

        $this->assertSame(0, CatalogueImageRemoval::count());
    }
}
