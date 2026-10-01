<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\ImageSource;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\EditCatalogueCategory;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueImageRemoval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-57: the three actions on the category edit page, through Filament, plus
 * the page over real HTTP. The rules themselves are in `CategoryImageEditorTest`.
 */
class CatalogueCategoryImageEditingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->actingAs(User::factory()->staff()->create());
    }

    private function category(?int $legacyId = null): CatalogueCategory
    {
        static $n = 0;
        $n++;

        return CatalogueCategory::create(['slug' => "ui-cat-{$n}", 'sort' => $n, 'is_active' => true, 'legacy_id' => $legacyId]);
    }

    private function copyImage(CatalogueCategory $category, ?int $legacyId = 104): CatalogueCategoryImage
    {
        $image = CatalogueCategoryImage::create([
            'catalogue_category_id' => $category->id,
            'path' => "catalogue/categories/{$category->id}/derivative-old.jpg",
            'original_filename' => 'old.jpg',
            'ext' => 'jpg',
            'width' => 200,
            'height' => 100,
            'size' => 5,
            'source' => CatalogueCategoryImage::SOURCE_DERIVATIVE,
            'legacy_id' => $legacyId,
        ]);
        Storage::disk('public')->put($image->path, 'stale-copy');

        return $image;
    }

    public function test_the_upload_action_adds_the_picture(): void
    {
        $category = $this->category();

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->callAction('uploadCategoryImage', data: ['file' => UploadedFile::fake()->image('front.jpg', 640, 480)])
            ->assertHasNoActionErrors();

        $image = CatalogueCategoryImage::where('catalogue_category_id', $category->id)->firstOrFail();
        $this->assertNull($image->legacy_id);
        $this->assertSame(CatalogueCategoryImage::SOURCE_ORIGINAL, $image->source);
        Storage::disk('public')->assertExists($image->path);
    }

    public function test_the_upload_action_does_not_add_a_second_picture(): void
    {
        $category = $this->category();
        $existing = $this->copyImage($category);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->callAction('uploadCategoryImage', data: ['file' => UploadedFile::fake()->image('front.jpg', 640, 480)]);

        $this->assertSame([$existing->id], CatalogueCategoryImage::pluck('id')->all());
        $this->assertSame(CatalogueCategoryImage::SOURCE_DERIVATIVE, $existing->fresh()->source);
    }

    public function test_the_replace_action_turns_a_copy_into_an_original_with_derivatives(): void
    {
        $category = $this->category(40);
        $image = $this->copyImage($category);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->callAction('replaceCategoryImage', data: ['file' => UploadedFile::fake()->image('new.jpg', 800, 600)]);

        $image->refresh();
        $this->assertSame(CatalogueCategoryImage::SOURCE_ORIGINAL, $image->source);
        $this->assertSame(800, $image->width);
        Storage::disk('public')->assertExists($image->path);
        Storage::disk('public')->assertExists((new ImageDerivativeService)->derivativePath($image->path, 400, 'jpeg'));
    }

    public function test_the_delete_action_removes_row_and_files_and_writes_a_category_trace(): void
    {
        $category = $this->category(40);
        $image = $this->copyImage($category, 104);
        $path = $image->path;

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->callAction('deleteCategoryImage');

        $this->assertSame(0, CatalogueCategoryImage::count());
        Storage::disk('public')->assertMissing($path);
        $trace = CatalogueImageRemoval::firstOrFail();
        $this->assertSame(ImageSource::Category, $trace->source);
        $this->assertSame(104, $trace->legacy_id);
    }

    public function test_actions_never_touch_another_categorys_picture(): void
    {
        $mine = $this->category();
        $other = $this->category();
        $theirs = $this->copyImage($other, 105);

        Livewire::test(EditCatalogueCategory::class, ['record' => $mine->getRouteKey()])
            ->callAction('deleteCategoryImage', arguments: ['image' => $theirs->id])
            ->callAction('replaceCategoryImage', data: ['file' => UploadedFile::fake()->image('x.jpg', 300, 200)], arguments: ['image' => $theirs->id]);

        $this->assertSame(CatalogueCategoryImage::SOURCE_DERIVATIVE, $theirs->fresh()->source);
        $this->assertSame(0, CatalogueImageRemoval::count());
    }

    public function test_the_edit_page_over_http_offers_upload_without_a_picture_and_replace_with_one(): void
    {
        $category = $this->category();
        $url = CatalogueCategoryResource::getUrl('edit', ['record' => $category]);

        $this->get($url)->assertOk()
            ->assertSee("mountAction('uploadCategoryImage')", false)
            ->assertDontSee("mountAction('replaceCategoryImage')", false);

        $this->copyImage($category);

        $this->get($url)->assertOk()
            ->assertSee("mountAction('replaceCategoryImage')", false)
            ->assertSee("mountAction('deleteCategoryImage')", false)
            ->assertDontSee("mountAction('uploadCategoryImage')", false)
            ->assertSee('old.jpg');
    }
}
