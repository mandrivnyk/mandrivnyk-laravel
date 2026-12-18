<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Enums\WeekendMode;
use App\Modules\Rental\Filament\Pages\RentalCatalogue;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Images\GalleryEditor;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueTag;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-662 (docs/tasks/P-662-clone-catalogue-product.md): the row action makes a
 * deep draft copy and the source stays untouched. P-666 renamed it to
 * «Клонувати» and put it on «Каталог прокату» too, from one definition.
 */
class CatalogueProductCloneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-673: as a member of staff with no language of his own sees the panel. The labels are
        // `__()` now, and this test builds the screen WITHOUT a request, so no middleware pins the
        // language and `app.locale` - `en`, the state nobody is ever in - would answer instead. Over
        // HTTP the panel pins it itself (SetAdminLocale), and `AdminLocaleTest` holds that `en` is
        // still what an untouched application says, so the pin stays here and not in `Tests\TestCase`.
        app()->setLocale((string) config('locales.default'));

        $this->actingAs(User::factory()->create());
        Storage::fake('public');
    }

    /**
     * @return array{product: CatalogueProduct, main: CatalogueProductVariant, other: CatalogueProductVariant, image: CatalogueImage}
     */
    private function source(): array
    {
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        $product = CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => 'nevis-flex',
            'short_name' => 'Nevis',
            'video_url' => 'https://example.test/v',
            'is_rentable' => true,
            'is_published' => true,
            'servicing_days' => 2,
        ]);
        $product->categories()->attach($category->id, ['sort' => 3]);
        $tag = CatalogueTag::create([]);
        $product->tags()->attach($tag->id);

        $product->translations()->create(['locale' => 'uk', 'name' => 'Кішки', 'kit' => 'Сумка', 'seo_title' => 'Seo uk']);
        $product->translations()->create(['locale' => 'ru', 'name' => 'Кошки', 'kit' => 'Сумка ру', 'seo_description' => 'Seo ru']);

        $main = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => VariantCondition::Used,
            'article' => 'ART-1', 'barcode' => '111', 'price' => 500, 'is_available' => true, 'stock' => 4, 'sort' => 0,
        ]);
        $other = CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => VariantCondition::New,
            'article' => 'ART-2', 'barcode' => '222', 'price' => 900, 'is_available' => true, 'stock' => 2, 'sort' => 1,
        ]);
        $product->forceFill(['main_variant_id' => $main->id])->save();

        $image = CatalogueImage::create([
            'catalogue_product_id' => $product->id, 'path' => "catalogue/{$product->id}/7-front.jpg",
            'original_filename' => 'front.jpg', 'ext' => 'jpg', 'width' => 640, 'height' => 480, 'size' => 10,
            'sort' => 0, 'source' => CatalogueImage::SOURCE_ORIGINAL,
        ]);
        Storage::disk('public')->put($image->path, 'bytes');
        $image->variants()->attach($main->id, ['sort' => 0]);

        return compact('product', 'main', 'other', 'image');
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(CatalogueProduct $product): array
    {
        return [
            'product' => DB::table('catalogue_products')->where('id', $product->id)->first(),
            'translations' => DB::table('catalogue_product_translations')->where('catalogue_product_id', $product->id)->orderBy('id')->get()->all(),
            'variants' => DB::table('catalogue_product_variants')->where('catalogue_product_id', $product->id)->orderBy('id')->get()->all(),
            'images' => DB::table('catalogue_images')->where('catalogue_product_id', $product->id)->orderBy('id')->get()->all(),
            'categories' => DB::table('catalogue_category_product')->where('catalogue_product_id', $product->id)->get()->all(),
            'tags' => DB::table('catalogue_product_tag')->where('catalogue_product_id', $product->id)->get()->all(),
        ];
    }

    public function test_the_row_action_makes_a_draft_copy_and_opens_its_edit_screen(): void
    {
        ['product' => $product, 'main' => $main, 'other' => $other, 'image' => $image] = $this->source();
        $before = $this->snapshot($product);

        $test = Livewire::test(ListCatalogueProducts::class)->callTableAction('clone', $product);
        $test->assertHasNoTableActionErrors();

        $copy = CatalogueProduct::where('id', '!=', $product->id)->firstOrFail();
        $test->assertRedirect(CatalogueProductResource::getUrl('edit', ['record' => $copy]));

        // The row: a draft with its own unique slug, the rest carried over.
        $this->assertFalse($copy->is_published);
        $this->assertNotSame($product->slug, $copy->slug);
        $this->assertSame($product->catalogue_category_id, $copy->catalogue_category_id);
        $this->assertSame('Nevis', $copy->short_name);
        $this->assertSame('https://example.test/v', $copy->video_url);

        // Translations of every locale, kit and seo included.
        $translations = $copy->translations()->orderBy('locale')->get()->keyBy('locale');
        $this->assertCount(2, $translations);
        $this->assertSame('Сумка', $translations['uk']->kit);
        $this->assertSame('Seo uk', $translations['uk']->seo_title);
        $this->assertSame('Кошки', $translations['ru']->name);
        $this->assertSame('Seo ru', $translations['ru']->seo_description);

        // Variants: price/condition/sort kept, identifiers and stock reset.
        $variants = $copy->variants()->get();
        $this->assertCount(2, $variants);
        $this->assertSame([VariantCondition::Used, VariantCondition::New], $variants->pluck('condition')->all());
        $this->assertSame(['500.00', '900.00'], $variants->pluck('price')->all());
        foreach ($variants as $variant) {
            $this->assertNull($variant->article);
            $this->assertNull($variant->barcode);
            $this->assertSame(0, $variant->stock);
            $this->assertFalse($variant->is_available);
            $this->assertNotContains($variant->id, [$main->id, $other->id]);
        }
        $this->assertSame($variants->first()->id, $copy->main_variant_id);

        // Pivots.
        $this->assertSame($product->categories()->pluck('catalogue_categories.id')->all(), $copy->categories()->pluck('catalogue_categories.id')->all());
        $this->assertSame($product->tags()->pluck('catalogue_tags.id')->all(), $copy->tags()->pluck('catalogue_tags.id')->all());

        // Photo: an independent row with its own file, linked to the copied variant.
        $copyImage = $copy->images()->firstOrFail();
        $this->assertNotSame($image->id, $copyImage->id);
        $this->assertNotSame($image->path, $copyImage->path);
        Storage::disk('public')->assertExists($copyImage->path);
        Storage::disk('public')->assertExists($image->path);
        $this->assertSame([$variants->first()->id], $copyImage->variants()->pluck('catalogue_product_variants.id')->all());

        // The source is byte-for-byte what it was (photo link too).
        $this->assertEquals($before, $this->snapshot($product));
        $this->assertSame([$main->id], $image->variants()->pluck('catalogue_product_variants.id')->all());
        $this->assertTrue($product->fresh()->is_published);
    }

    public function test_cloning_twice_gives_distinct_slugs(): void
    {
        ['product' => $product] = $this->source();

        Livewire::test(ListCatalogueProducts::class)
            ->callTableAction('clone', $product)
            ->callTableAction('clone', $product);

        $slugs = CatalogueProduct::pluck('slug')->all();
        $this->assertCount(3, $slugs);
        $this->assertCount(3, array_unique($slugs));
    }

    public function test_deleting_the_copys_photo_leaves_the_sources_file(): void
    {
        ['product' => $product, 'image' => $image] = $this->source();

        Livewire::test(ListCatalogueProducts::class)->callTableAction('clone', $product);
        $copyImage = CatalogueProduct::where('id', '!=', $product->id)->firstOrFail()->images()->firstOrFail();

        app(GalleryEditor::class)->deleteImage($copyImage);

        Storage::disk('public')->assertExists($image->path);
        $this->assertDatabaseHas('catalogue_images', ['id' => $image->id]);
    }

    public function test_the_copy_gets_its_own_tariff_with_the_same_tiers(): void
    {
        ['product' => $product] = $this->source();
        $tariff = RentalTariff::create([
            'catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 40,
            'tier_count' => 2, 'weekend_mode' => 'disabled', 'legacy_id' => 77,
        ]);
        $tariff->tiers()->create(['day' => 1, 'price' => 100]);
        $tariff->tiers()->create(['day' => 3, 'price' => 250]);
        $before = [
            DB::table('rental_tariffs')->where('id', $tariff->id)->first(),
            DB::table('rental_tariff_tiers')->where('tariff_id', $tariff->id)->orderBy('id')->get()->all(),
        ];

        Livewire::test(ListCatalogueProducts::class)->callTableAction('clone', $product);

        $copy = CatalogueProduct::where('id', '!=', $product->id)->firstOrFail();
        $new = $copy->tariff;
        $this->assertNotNull($new);
        $this->assertNotSame($tariff->id, $new->id);
        $this->assertSame($copy->id, $new->catalogue_product_id);
        $this->assertSame('UAH', $new->currency);
        $this->assertSame('40.00', $new->price_next);
        $this->assertSame(2, $new->tier_count);
        $this->assertSame(WeekendMode::Disabled, $new->weekend_mode);
        $this->assertNull($new->legacy_id);

        $tiers = $new->tiers()->orderBy('day')->get();
        $this->assertSame([1, 3], $tiers->pluck('day')->all());
        $this->assertSame(['100.00', '250.00'], $tiers->pluck('price')->all());
        $this->assertEmpty(array_intersect($tiers->pluck('id')->all(), $tariff->tiers()->pluck('id')->all()));

        // Editing the copy's tier does not touch the source.
        $tiers->first()->update(['price' => 1]);
        $this->assertEquals($before, [
            DB::table('rental_tariffs')->where('id', $tariff->id)->first(),
            DB::table('rental_tariff_tiers')->where('tariff_id', $tariff->id)->orderBy('id')->get()->all(),
        ]);
    }

    public function test_a_product_without_a_tariff_clones_without_one(): void
    {
        ['product' => $product] = $this->source();

        Livewire::test(ListCatalogueProducts::class)->callTableAction('clone', $product);

        $copy = CatalogueProduct::where('id', '!=', $product->id)->firstOrFail();
        $this->assertNull($copy->tariff);
        $this->assertSame(0, RentalTariff::count());
    }

    /**
     * P-666: the same action in the row of «Каталог прокату» — the screen the
     * catalogue is actually browsed on. Not «does the button exist»: it is
     * called here, so the whole copy (tariff included) is proved from this
     * table too, and the source is snapshotted before and after.
     */
    public function test_the_catalogue_screen_clones_through_the_same_action(): void
    {
        ['product' => $product, 'image' => $image] = $this->source();
        $tariff = RentalTariff::create([
            'catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 40,
            'tier_count' => 1, 'weekend_mode' => 'disabled',
        ]);
        $tariff->tiers()->create(['day' => 1, 'price' => 100]);
        $before = $this->snapshot($product);

        $test = Livewire::test(RentalCatalogue::class)->callTableAction('clone', $product);
        $test->assertHasNoTableActionErrors();

        $copy = CatalogueProduct::where('id', '!=', $product->id)->firstOrFail();
        $test->assertRedirect(CatalogueProductResource::getUrl('edit', ['record' => $copy]));

        $this->assertFalse($copy->is_published);
        $this->assertNotSame($product->slug, $copy->slug);
        $this->assertCount(2, $copy->translations);
        $this->assertCount(2, $copy->variants);
        $this->assertNotNull($copy->tariff);
        $this->assertSame([1], $copy->tariff->tiers()->pluck('day')->all());
        $this->assertNotSame($image->path, $copy->images()->firstOrFail()->path);

        $this->assertEquals($before, $this->snapshot($product));
        $this->assertTrue($product->fresh()->is_published);
    }

    /** P-666: one word on both screens, because there is one definition. */
    public function test_both_screens_call_the_action_the_same_word(): void
    {
        ['product' => $product] = $this->source();

        Livewire::test(ListCatalogueProducts::class)
            ->assertTableActionExists('clone', record: $product)
            ->assertTableActionHasLabel('clone', 'Клонувати', $product);

        Livewire::test(RentalCatalogue::class)
            ->assertTableActionExists('clone', record: $product)
            ->assertTableActionHasLabel('clone', 'Клонувати', $product);
    }

    /**
     * P-666 asked for one definition, not two agreeing ones: the page takes the
     * action from the resource. A second `Action::make('clone')` would pass the
     * label test above on the day it was written and drift silently afterwards,
     * so the absence is what is held here.
     */
    public function test_the_catalogue_page_defines_no_clone_action_of_its_own(): void
    {
        $page = file_get_contents(base_path('app/Modules/Rental/Filament/Pages/RentalCatalogue.php'));

        $this->assertStringContainsString('CatalogueProductResource::cloneAction()', $page);
        $this->assertStringNotContainsString("Action::make('clone')", $page);
        $this->assertStringNotContainsString('ProductCloner', $page);
    }
}
