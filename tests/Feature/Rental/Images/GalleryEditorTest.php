<?php

namespace Tests\Feature\Rental\Images;

use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Images\GalleryEditor;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * docs/tasks/P-28-gallery-editing.md: the five hand-editing actions, tested
 * at the domain-service level (no Filament/Livewire involved) — the wiring
 * itself (`ManagesProductGallery`, the modal schemas, `mountAction()`) is
 * covered separately by `CatalogueProductGalleryEditingTest`. `Storage::fake('public')`
 * throughout (CLAUDE.md: writes only ever go to the test database/disk, never
 * dev).
 */
class GalleryEditorTest extends TestCase
{
    use RefreshDatabase;

    private function makeProduct(): CatalogueProduct
    {
        static $n = 0;
        $n++;

        $category = CatalogueCategory::create(['sort' => $n, 'is_active' => true]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => "product-{$n}",
            'is_rentable' => true,
            'max_quantity' => 1,
            'servicing_days' => 1,
        ]);
    }

    private function makeVariant(CatalogueProduct $product): CatalogueProductVariant
    {
        return CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
        ]);
    }

    private function editor(): GalleryEditor
    {
        return new GalleryEditor(new ImageDerivativeService, 'public');
    }

    public function test_adding_an_image_measures_the_real_file_and_generates_derivatives(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();

        $image = $this->editor()->addImage($product, UploadedFile::fake()->image('front.jpg', 640, 480));

        $this->assertNull($image->legacy_id, 'a hand-added row must never carry a legacy_id');
        $this->assertSame($product->id, $image->catalogue_product_id);
        $this->assertSame(CatalogueImage::SOURCE_ORIGINAL, $image->source);
        $this->assertSame(640, $image->width);
        $this->assertSame(480, $image->height);
        $this->assertNotNull($image->size);
        Storage::disk('public')->assertExists($image->path);

        $service = new ImageDerivativeService;
        foreach (['avif', 'webp', 'jpeg'] as $format) {
            Storage::disk('public')->assertExists($service->derivativePath($image->path, 160, $format));
        }
    }

    public function test_adding_a_second_image_appends_after_the_first_by_sort(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $editor = $this->editor();

        $first = $editor->addImage($product, UploadedFile::fake()->image('a.jpg', 300, 200));
        $second = $editor->addImage($product, UploadedFile::fake()->image('b.jpg', 300, 200));

        $this->assertTrue($second->sort > $first->sort);
    }

    /**
     * The card's "Рішення, ухвалені наперед": "Заміна перемикає source" —
     * a `derivative`-sourced row becomes `original`, and the row keeps its
     * id, its place in the gallery (`sort`), and its variant links.
     */
    public function test_replacing_an_image_flips_derivative_source_to_original_and_keeps_its_place_and_links(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product);

        $image = CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => "catalogue/{$product->id}/old.jpg",
            'original_filename' => 'old.jpg',
            'ext' => 'jpg',
            'width' => 500,
            'height' => 300,
            'size' => 111,
            'sort' => 4,
            'source' => CatalogueImage::SOURCE_DERIVATIVE,
        ]);
        Storage::disk('public')->put($image->path, 'stale-legacy-copy-bytes');
        $variant->images()->attach($image->id, ['sort' => 0]);
        $imageId = $image->id;

        $replaced = $this->editor()->replaceImage($image, UploadedFile::fake()->image('new.jpg', 800, 600));

        $this->assertSame($imageId, $replaced->id, 'same row, not a new one');
        $this->assertSame(4, $replaced->sort, 'place in the gallery order is preserved');
        $this->assertSame(CatalogueImage::SOURCE_ORIGINAL, $replaced->source);
        $this->assertSame(800, $replaced->width);
        $this->assertSame(600, $replaced->height);
        $this->assertNotSame("catalogue/{$product->id}/old.jpg", $replaced->path, 'a fresh path, not overwriting the old file in place');
        Storage::disk('public')->assertExists($replaced->path);
        // The stale file is left behind, unreferenced — same "state it, don't
        // silently delete it" choice ImageImporter already makes (E-08).
        Storage::disk('public')->assertExists("catalogue/{$product->id}/old.jpg");

        $this->assertSame(
            [$imageId],
            $variant->images()->pluck('catalogue_images.id')->all(),
            'the variant link survives the replace untouched'
        );

        $service = new ImageDerivativeService;
        Storage::disk('public')->assertExists($service->derivativePath($replaced->path, 160, 'jpeg'));
    }

    /**
     * P-48: removing one photo is complete — row, original and every
     * derivative (all widths, all formats).
     */
    public function test_deleting_an_image_removes_the_row_and_the_original_and_every_derivative(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $image = $this->editor()->addImage($product, UploadedFile::fake()->image('gone.jpg', 900, 600));
        $service = new ImageDerivativeService;

        $expected = [$image->path];
        foreach ([160, 400, 800] as $width) {
            foreach (array_keys(ImageDerivativeService::FORMATS) as $format) {
                $expected[] = $service->derivativePath($image->path, $width, $format);
            }
        }
        foreach ($expected as $path) {
            Storage::disk('public')->assertExists($path);
        }

        $this->editor()->deleteImage($image);

        $this->assertDatabaseMissing('catalogue_images', ['id' => $image->id]);
        foreach ($expected as $path) {
            Storage::disk('public')->assertMissing($path);
        }
        $this->assertSame([], Storage::disk('public')->allFiles(), 'nothing of this photo remains anywhere');
    }

    public function test_deleting_a_legacy_image_writes_a_trace_with_the_signed_in_user(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $image = $this->editor()->addImage($product, UploadedFile::fake()->image('a.jpg', 900, 600));
        $image->update(['legacy_id' => 8_100_001]);
        $user = \App\Models\User::forceCreate(['name' => 'P52', 'email' => 'p52-a@example.test', 'password' => 'x']);

        $this->actingAs($user);
        $this->editor()->deleteImage($image);

        $trace = \App\Modules\Rental\Models\CatalogueImageRemoval::where('legacy_id', 8_100_001)->firstOrFail();
        $this->assertSame('product', $trace->source->value);
        $this->assertSame($user->id, $trace->removed_by);
        $this->assertNotNull($trace->removed_at);
    }

    public function test_deleting_a_legacy_image_without_a_session_writes_a_trace_without_actor(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $image = $this->editor()->addImage($product, UploadedFile::fake()->image('a.jpg', 900, 600));
        $image->update(['legacy_id' => 8_100_002]);

        $this->editor()->deleteImage($image);

        $trace = \App\Modules\Rental\Models\CatalogueImageRemoval::where('legacy_id', 8_100_002)->firstOrFail();
        $this->assertNull($trace->removed_by);
    }

    public function test_deleting_a_hand_made_image_leaves_no_trace(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $image = $this->editor()->addImage($product, UploadedFile::fake()->image('a.jpg', 900, 600));

        $this->editor()->deleteImage($image);

        $this->assertSame(0, \App\Modules\Rental\Models\CatalogueImageRemoval::count());
    }

    public function test_deleting_an_image_leaves_every_other_file_alone(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $editor = $this->editor();
        $keep = $editor->addImage($product, UploadedFile::fake()->image('keep.jpg', 900, 600));
        $gone = $editor->addImage($product, UploadedFile::fake()->image('gone.jpg', 900, 600));

        // A foreign row whose original is named exactly like one of the
        // deleted photo's derivatives, and a stray unrelated file next to it.
        $lookalikePath = (new ImageDerivativeService)->derivativePath($gone->path, 400, 'jpeg');
        $foreign = CatalogueImage::create([
            'catalogue_product_id' => $product->id,
            'path' => $lookalikePath,
            'original_filename' => 'lookalike.jpg',
            'ext' => 'jpg',
            'width' => 400,
            'height' => 300,
            'size' => 3,
            'sort' => 9,
            'source' => CatalogueImage::SOURCE_ORIGINAL,
        ]);
        Storage::disk('public')->put($lookalikePath, 'foreign-original');
        Storage::disk('public')->put("catalogue/{$product->id}/stray.txt", 'x');

        $before = collect(Storage::disk('public')->allFiles());
        $goneFiles = $before->filter(fn ($f) => str_starts_with(basename($f), pathinfo($gone->path, PATHINFO_FILENAME)));

        $editor->deleteImage($gone);

        $after = collect(Storage::disk('public')->allFiles());
        $this->assertTrue($after->contains($lookalikePath), 'a path another row owns survives');
        $this->assertSame('foreign-original', Storage::disk('public')->get($lookalikePath));
        $this->assertTrue($after->contains("catalogue/{$product->id}/stray.txt"));
        $this->assertTrue($after->contains($keep->path));
        $this->assertSame(
            $before->diff($goneFiles)->push($lookalikePath)->unique()->sort()->values()->all(),
            $after->sort()->values()->all(),
            'exactly the deleted photo\'s own files are gone, nothing else',
        );
        $this->assertDatabaseHas('catalogue_images', ['id' => $foreign->id]);
    }

    public function test_reordering_rewrites_sort_in_the_given_order(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $editor = $this->editor();
        $a = $editor->addImage($product, UploadedFile::fake()->image('a.jpg', 300, 200));
        $b = $editor->addImage($product, UploadedFile::fake()->image('b.jpg', 300, 200));
        $c = $editor->addImage($product, UploadedFile::fake()->image('c.jpg', 300, 200));

        $editor->reorderImages($product, [$c->id, $a->id, $b->id]);

        $this->assertSame(1, $a->fresh()->sort);
        $this->assertSame(2, $b->fresh()->sort);
        $this->assertSame(0, $c->fresh()->sort);
    }

    /**
     * A stale or tampered order list (the card's own worry: this comes back
     * from the browser after a drag gesture) must not move a row belonging
     * to a different product.
     */
    public function test_reordering_ignores_an_id_that_does_not_belong_to_the_product(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $otherProduct = $this->makeProduct();
        $editor = $this->editor();
        $own = $editor->addImage($product, UploadedFile::fake()->image('own.jpg', 300, 200));
        $foreign = $editor->addImage($otherProduct, UploadedFile::fake()->image('foreign.jpg', 300, 200));
        $foreignOriginalSort = $foreign->sort;

        $editor->reorderImages($product, [$foreign->id, $own->id]);

        $this->assertSame($foreignOriginalSort, $foreign->fresh()->sort, 'a foreign id must not be moved');
    }

    /**
     * The card's fifth action, done as one screen: checking a variant
     * assigns the image to it, unchecking one (by leaving it out of the
     * next call) unassigns it — both through the same `sync()`.
     */
    public function test_syncing_variant_assignments_both_assigns_and_unassigns(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $variantA = $this->makeVariant($product);
        $variantB = $this->makeVariant($product);
        $image = $this->editor()->addImage($product, UploadedFile::fake()->image('photo.jpg', 300, 200));

        $this->editor()->syncVariantAssignments($product, $image, [$variantA->id]);
        $this->assertSame([$variantA->id], $image->variants()->pluck('catalogue_product_variants.id')->all());

        $this->editor()->syncVariantAssignments($product, $image, [$variantB->id]);
        $this->assertSame(
            [$variantB->id],
            $image->variants()->pluck('catalogue_product_variants.id')->all(),
            'variantA must be unassigned, variantB assigned — one sync() call'
        );

        $this->editor()->syncVariantAssignments($product, $image, []);
        $this->assertSame([], $image->variants()->pluck('catalogue_product_variants.id')->all());
    }

    public function test_syncing_variant_assignments_ignores_a_variant_that_does_not_belong_to_the_product(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $otherProduct = $this->makeProduct();
        $foreignVariant = $this->makeVariant($otherProduct);
        $image = $this->editor()->addImage($product, UploadedFile::fake()->image('photo.jpg', 300, 200));

        $this->editor()->syncVariantAssignments($product, $image, [$foreignVariant->id]);

        $this->assertSame([], $image->variants()->pluck('catalogue_product_variants.id')->all());
    }
}
