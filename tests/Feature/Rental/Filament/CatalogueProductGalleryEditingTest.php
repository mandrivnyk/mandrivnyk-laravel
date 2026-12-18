<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Catalogue\VariantsBlockPresenter;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Images\ImageDerivativeService;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CurrentShopSetting;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-28-gallery-editing.md: the Filament wiring for the five
 * hand-editing actions — upload, replace, remove, reorder, assign/unassign
 * to a variant (`App\Modules\Rental\Filament\Support\ManagesProductGallery`).
 * The write behaviour itself is covered directly by `GalleryEditorTest`;
 * this file is about the wiring: does `mountAction`/`callAction` actually
 * reach `GalleryEditor`, does the modal read `$arguments` correctly, and
 * does a crafted argument stay scoped to the product being edited.
 */
class CatalogueProductGalleryEditingTest extends TestCase
{
    use RefreshDatabase;

    private function makeProduct(array $overrides = []): CatalogueProduct
    {
        static $n = 0;
        $n++;

        $category = CatalogueCategory::create(['sort' => $n, 'is_active' => true]);

        return CatalogueProduct::create(array_merge([
            'catalogue_category_id' => $category->id,
            'slug' => "product-{$n}",
            'is_rentable' => true,
            'servicing_days' => 1,
        ], $overrides));
    }

    private function makeVariant(CatalogueProduct $product): CatalogueProductVariant
    {
        return CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id,
            'condition' => VariantCondition::New,
        ]);
    }

    private function makeImage(CatalogueProduct $product, array $overrides = []): CatalogueImage
    {
        static $n = 0;
        $n++;

        return CatalogueImage::create(array_merge([
            'catalogue_product_id' => $product->id,
            'path' => "catalogue/{$product->id}/photo-{$n}.jpg",
            'original_filename' => "photo-{$n}.jpg",
            'ext' => 'jpg',
            'width' => 640,
            'height' => 480,
            'size' => 123,
            'sort' => $n,
            'source' => CatalogueImage::SOURCE_ORIGINAL,
        ], $overrides));
    }

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));

        $this->actingAs(User::factory()->create());
    }

    public function test_uploading_a_photo_adds_it_to_the_gallery_without_a_legacy_id(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->callAction('uploadImages', data: [
                'images' => [UploadedFile::fake()->image('front.jpg', 640, 480)],
            ]);

        $image = CatalogueImage::where('catalogue_product_id', $product->id)->firstOrFail();
        $this->assertNull($image->legacy_id);
        $this->assertSame(CatalogueImage::SOURCE_ORIGINAL, $image->source);
        Storage::disk('public')->assertExists($image->path);
    }

    public function test_replacing_a_photo_flips_its_source_and_keeps_its_variant_link(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product);
        $image = $this->makeImage($product, ['source' => CatalogueImage::SOURCE_DERIVATIVE]);
        Storage::disk('public')->put($image->path, 'stale-bytes');
        $variant->images()->attach($image->id, ['sort' => 0]);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->callAction('replaceImage', data: [
                'file' => UploadedFile::fake()->image('new.jpg', 300, 200),
            ], arguments: ['image' => $image->id]);

        $image->refresh();
        $this->assertSame(CatalogueImage::SOURCE_ORIGINAL, $image->source);
        $this->assertSame([$image->id], $variant->images()->pluck('catalogue_images.id')->all());
    }

    public function test_deleting_a_photo_removes_the_row_and_the_file(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $image = $this->makeImage($product);
        Storage::disk('public')->put($image->path, 'bytes');

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->callAction('deleteImage', arguments: ['image' => $image->id]);

        $this->assertDatabaseMissing('catalogue_images', ['id' => $image->id]);
        Storage::disk('public')->assertMissing($image->path);
    }

    public function test_assigning_variants_via_the_checkbox_list_syncs_the_pivot(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $variantA = $this->makeVariant($product);
        $variantB = $this->makeVariant($product);
        $image = $this->makeImage($product);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->callAction('assignVariants', data: [
                'variant_ids' => [$variantA->id],
            ], arguments: ['image' => $image->id]);

        $this->assertSame([$variantA->id], $image->variants()->pluck('catalogue_product_variants.id')->all());

        // Re-opening with a different set both assigns B and unassigns A —
        // the card's "призначити ... й зняти призначення" done in one screen.
        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->callAction('assignVariants', data: [
                'variant_ids' => [$variantB->id],
            ], arguments: ['image' => $image->id]);

        $this->assertSame([$variantB->id], $image->variants()->pluck('catalogue_product_variants.id')->all());
    }

    public function test_the_assign_variants_modal_is_pre_checked_with_the_images_current_assignments(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product);
        $image = $this->makeImage($product);
        $variant->images()->attach($image->id, ['sort' => 0]);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->mountAction('assignVariants', arguments: ['image' => $image->id])
            ->assertSchemaStateSet(['variant_ids' => [$variant->id]]);
    }

    public function test_reordering_via_the_plain_livewire_method_rewrites_sort(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $a = $this->makeImage($product, ['sort' => 0]);
        $b = $this->makeImage($product, ['sort' => 1]);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->call('reorderImages', [$b->id, $a->id]);

        $this->assertSame(0, $b->fresh()->sort);
        $this->assertSame(1, $a->fresh()->sort);
    }

    /**
     * `$arguments['image']` is client-controllable — Livewire ships it back
     * over the wire on every `mountAction()` call — so an id belonging to a
     * different product's gallery must resolve to nothing rather than let
     * one product's edit screen touch another's photo.
     */
    public function test_an_action_cannot_replace_an_image_belonging_to_another_product(): void
    {
        Storage::fake('public');
        $owner = $this->makeProduct();
        $other = $this->makeProduct();
        $foreignImage = $this->makeImage($other);
        Storage::disk('public')->put($foreignImage->path, 'original-bytes');

        Livewire::test(EditCatalogueProduct::class, ['record' => $owner->getRouteKey()])
            ->callAction('replaceImage', data: [
                'file' => UploadedFile::fake()->image('new.jpg', 300, 200),
            ], arguments: ['image' => $foreignImage->id]);

        $foreignImage->refresh();
        $this->assertSame(CatalogueImage::SOURCE_ORIGINAL, $foreignImage->source);
        $this->assertSame("catalogue/{$other->id}/{$foreignImage->original_filename}", $foreignImage->path);
        Storage::disk('public')->assertExists($foreignImage->path);
        $this->assertSame('original-bytes', Storage::disk('public')->get($foreignImage->path));
    }

    public function test_an_action_cannot_delete_an_image_belonging_to_another_product(): void
    {
        Storage::fake('public');
        $owner = $this->makeProduct();
        $other = $this->makeProduct();
        $foreignImage = $this->makeImage($other);

        Livewire::test(EditCatalogueProduct::class, ['record' => $owner->getRouteKey()])
            ->callAction('deleteImage', arguments: ['image' => $foreignImage->id]);

        $this->assertDatabaseHas('catalogue_images', ['id' => $foreignImage->id]);
    }

    public function test_reordering_ignores_an_id_belonging_to_another_product(): void
    {
        Storage::fake('public');
        $owner = $this->makeProduct();
        $ownImage = $this->makeImage($owner, ['sort' => 0]);
        $other = $this->makeProduct();
        $foreignImage = $this->makeImage($other, ['sort' => 5]);

        Livewire::test(EditCatalogueProduct::class, ['record' => $owner->getRouteKey()])
            ->call('reorderImages', [$foreignImage->id, $ownImage->id]);

        $this->assertSame(5, $foreignImage->fresh()->sort, 'a foreign id must not be moved by another product\'s edit screen');
    }

    /**
     * A real HTTP request (ADR 0018's own reasoning, restated by every
     * sibling test file in this suite): `Livewire::test()` mounts the
     * component directly and bypasses the panel's authentication/authorization
     * middleware, so at least one assertion has to go through the actual
     * route.
     */
    public function test_a_real_http_request_shows_the_upload_button_and_per_photo_controls(): void
    {
        $user = User::factory()->staff()->create();
        Storage::fake('public');
        $product = $this->makeProduct();
        $this->makeVariant($product);
        $image = $this->makeImage($product);
        Storage::disk('public')->put(
            (new ImageDerivativeService)->derivativePath($image->path, 160, 'jpeg'),
            'not-a-real-jpeg'
        );

        $response = $this->actingAs($user)->get(
            EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()])
        );

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('wire:click="mountAction(\'uploadImages\')"', $html);
        $this->assertStringContainsString("wire:click=\"mountAction('replaceImage', { image: {$image->id} })\"", $html);
        $this->assertStringContainsString("wire:click=\"mountAction('deleteImage', { image: {$image->id} })\"", $html);
        $this->assertStringContainsString("wire:click=\"mountAction('assignVariants', { image: {$image->id} })\"", $html);
        $this->assertStringContainsString('Sortable.create(', $html);
        $this->assertStringContainsString("\$wire.call('reorderImages'", $html);
    }

    /**
     * The "Варіанти" button and note only make sense when the product has at
     * least one variant to assign a photo to.
     */
    public function test_the_variants_button_is_hidden_for_a_product_with_no_variants(): void
    {
        $user = User::factory()->staff()->create();
        Storage::fake('public');
        $product = $this->makeProduct();
        $image = $this->makeImage($product);

        $response = $this->actingAs($user)->get(
            EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()])
        );

        $response->assertOk();
        $this->assertStringNotContainsString(
            "wire:click=\"mountAction('assignVariants', { image: {$image->id} })\"",
            $response->getContent()
        );
    }

    /**
     * P-40: two variants of one product that share a name — the state is
     * what tells them apart, and the table shows it as a group heading the
     * window does not have, so it must be in the label. Product 10's case.
     */
    public function test_the_assign_window_tells_same_named_variants_apart_by_state_first(): void
    {
        Storage::fake('public');
        $product = $this->makeProduct();
        $used = $this->makeNamedVariant($product, VariantCondition::Used, 'Цвет: зеленый', ['article' => 'SkyLine 2 Lite', 'price' => '8600.00']);
        $new = $this->makeNamedVariant($product, VariantCondition::New, 'Цвет: зеленый', ['price' => '12250.00']);
        $image = $this->makeImage($product);

        $labels = VariantsBlockPresenter::variantLabels($product->load('variants.translations')->variants);

        $this->assertSame('Б/в · Цвет: зеленый · арт. SkyLine 2 Lite · 8 600 грн', $labels[$used->id]);
        $this->assertSame('Новий · Цвет: зеленый · 12 250 грн', $labels[$new->id]);

        $component = Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->mountAction('assignVariants', arguments: ['image' => $image->id]);

        $schema = (new \ReflectionMethod($component->instance(), 'getMountedActionSchema'))->invoke($component->instance());
        $options = collect($schema->getFlatComponents())->first(fn ($c) => $c instanceof CheckboxList);

        $this->assertSame($labels, $options->getOptions());
    }

    /**
     * P-40: a variant with neither name nor article gets words, not a lone
     * "#id"; and only genuinely identical labels earn "#id", as the last link.
     */
    public function test_a_nameless_variant_is_readable_and_id_is_added_only_to_true_duplicates(): void
    {
        $product = $this->makeProduct();
        $bare = $this->makeVariant($product);
        $bare->update(['barcode' => '4823081502000', 'price' => '931.00']);
        $twinA = $this->makeNamedVariant($product, VariantCondition::New, 'Цвет: серый');
        $twinB = $this->makeNamedVariant($product, VariantCondition::New, 'Цвет: серый');
        $noPrice = $this->makeNamedVariant($product, VariantCondition::Used, 'Цвет: красный');

        $labels = VariantsBlockPresenter::variantLabels($product->load('variants.translations')->variants);

        $this->assertSame('Новий · без назви · ШК 4823081502000 · 931 грн', $labels[$bare->id]);
        $this->assertSame("Новий · Цвет: серый · #{$twinA->id}", $labels[$twinA->id]);
        $this->assertSame("Новий · Цвет: серый · #{$twinB->id}", $labels[$twinB->id]);
        // No price is skipped, never printed as 0.
        $this->assertSame('Б/в · Цвет: красный', $labels[$noPrice->id]);
        $this->assertCount(4, array_unique($labels));

        $bareNothing = $this->makeVariant($product);
        $this->assertSame('Новий · без назви', VariantsBlockPresenter::variantLabel($bareNothing));
    }

    /**
     * P-40 (owner's call 2026-09-30): under a thumbnail there are the three
     * links and no information about variants at all — no label, no
     * "без варіанта", no title hint. The labels live in the assign window.
     */
    public function test_nothing_about_variants_is_shown_under_a_thumbnail(): void
    {
        $user = User::factory()->staff()->create();
        Storage::fake('public');
        $product = $this->makeProduct();
        $used = $this->makeNamedVariant($product, VariantCondition::Used, 'Цвет: зеленый');
        $new = $this->makeNamedVariant($product, VariantCondition::New, 'Цвет: зеленый');
        $assigned = $this->makeImage($product);
        $bare = $this->makeImage($product);
        $used->images()->attach($assigned->id, ['sort' => 0]);
        $new->images()->attach($assigned->id, ['sort' => 1]);

        $html = $this->actingAs($user)->get(
            EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()])
        )->assertOk()->getContent();

        $this->assertStringNotContainsString('gallery__variants-note', $html);
        $this->assertStringNotContainsString('без варіанта', $html);
        $this->assertStringNotContainsString('Б/в · Цвет: зеленый', $html);
        $this->assertStringContainsString("mountAction('assignVariants', { image: {$assigned->id} })", $html);
        $this->assertStringContainsString("mountAction('assignVariants', { image: {$bare->id} })", $html);
    }

    /**
     * docs/tasks/P-41-assigned-marker.md: a dot on the tile says only "assigned
     * to at least one variant" — presence is the signal.
     */
    public function test_only_an_assigned_photo_carries_the_marker_and_it_holds_no_variant_data(): void
    {
        $user = User::factory()->staff()->create();
        Storage::fake('public');
        $product = $this->makeProduct();
        $a = $this->makeNamedVariant($product, VariantCondition::Used, 'Цвет: зеленый');
        $b = $this->makeNamedVariant($product, VariantCondition::New, 'Цвет: зеленый');
        $assigned = $this->makeImage($product);
        $bare = $this->makeImage($product);
        $a->images()->attach($assigned->id, ['sort' => 0]);
        $b->images()->attach($assigned->id, ['sort' => 1]);

        $html = $this->actingAs($user)->get(
            EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()])
        )->assertOk()->getContent();

        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xpath = new \DOMXPath($doc);
        $items = $xpath->query('//*[contains(@class, "fi-rental-catalogue-gallery__item") and @data-image-id]');
        $this->assertSame(2, $items->length);

        $markers = [];
        foreach ($items as $item) {
            $markers[(int) $item->getAttribute('data-image-id')] = $xpath->query('.//*[contains(@class, "fi-rental-catalogue-gallery__assigned")]', $item);
        }
        $this->assertSame(1, $markers[$assigned->id]->length);
        $this->assertSame(0, $markers[$bare->id]->length);

        $dot = $markers[$assigned->id]->item(0);
        $this->assertSame('Призначено варіанту', $dot->getAttribute('aria-label'));
        $this->assertSame('img', $dot->getAttribute('role'));
        $this->assertFalse($dot->hasAttribute('title'));
        $this->assertSame('', trim($dot->textContent));
    }

    public function test_the_marker_adds_no_queries_however_many_photos_are_assigned(): void
    {
        $user = User::factory()->staff()->create();
        Storage::fake('public');
        $product = $this->makeProduct();
        $variant = $this->makeNamedVariant($product, VariantCondition::Used, 'Цвет: зеленый');
        $url = EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]);
        $this->actingAs($user);

        $first = $this->makeImage($product);
        $variant->images()->attach($first->id, ['sort' => 0]);
        \DB::flushQueryLog();
        app(CurrentShopSetting::class)->forget(); // P-286: every measured request asks for the grid, as a request of its own does
        \DB::enableQueryLog();
        $this->get($url)->assertOk();
        $one = count(\DB::getQueryLog());

        foreach (range(1, 5) as $n) {
            $extra = $this->makeImage($product);
            $variant->images()->attach($extra->id, ['sort' => $n]);
        }
        \DB::flushQueryLog();
        app(CurrentShopSetting::class)->forget(); // P-286: every measured request asks for the grid, as a request of its own does
        $this->get($url)->assertOk();
        $six = count(\DB::getQueryLog());
        \DB::disableQueryLog();

        $this->assertSame($one, $six);
    }

    private function makeNamedVariant(CatalogueProduct $product, VariantCondition $condition, string $name, array $overrides = []): CatalogueProductVariant
    {
        $variant = CatalogueProductVariant::create(array_merge([
            'catalogue_product_id' => $product->id,
            'condition' => $condition,
        ], $overrides));
        $variant->translations()->create(['locale' => 'ru', 'name' => $name]);

        return $variant;
    }
}
