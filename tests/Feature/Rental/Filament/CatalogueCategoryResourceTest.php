<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\CreateCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\EditCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\ListCatalogueCategories;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryImage;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-04-rental-catalogue-admin.md, item 2: the category tree,
 * with the same translation shape as products (ADR 0009).
 */
class CatalogueCategoryResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->actingAs(User::factory()->create());
    }

    public function test_the_list_page_renders(): void
    {
        CatalogueCategory::create(['sort' => 1, 'is_active' => true]);

        Livewire::test(ListCatalogueCategories::class)->assertSuccessful();
    }

    public function test_creating_a_category_with_both_translations_saves_all_of_it(): void
    {
        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm([
                'slug' => 'namety',
                'is_active' => true,
                'translations' => [
                    'uk' => ['name' => 'Намети'],
                    'ru' => ['name' => 'Палатки'],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = CatalogueCategory::where('slug', 'namety')->firstOrFail();
        $this->assertSame('Намети', CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'uk')->value('name'));
        $this->assertSame('Палатки', CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'ru')->value('name'));
    }

    public function test_creating_a_category_without_a_ukrainian_name_does_not_create_a_blank_uk_translation(): void
    {
        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm([
                'slug' => 'ryukzaky',
                'is_active' => true,
                'translations' => [
                    'ru' => ['name' => 'Рюкзаки'],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = CatalogueCategory::where('slug', 'ryukzaky')->firstOrFail();
        $this->assertNull(CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'uk')->first());
    }

    public function test_editing_a_category_does_not_lose_its_existing_translations(): void
    {
        $category = CatalogueCategory::create(['sort' => 7, 'is_active' => true, 'slug' => 'palatki']);
        CatalogueCategoryTranslation::create(['catalogue_category_id' => $category->id, 'locale' => 'ru', 'name' => 'Палатки']);
        CatalogueCategoryTranslation::create(['catalogue_category_id' => $category->id, 'locale' => 'uk', 'name' => 'Намети']);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(7, $category->fresh()->sort, 'saving the form must leave the drag-set order alone');
        $this->assertSame('Палатки', CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'ru')->value('name'));
        $this->assertSame('Намети', CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'uk')->value('name'));
    }

    public function test_the_edit_form_preloads_an_existing_translation_and_leaves_a_missing_one_blank(): void
    {
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        CatalogueCategoryTranslation::create(['catalogue_category_id' => $category->id, 'locale' => 'ru', 'name' => 'Палатки']);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->assertFormSet([
                'translations.ru.name' => 'Палатки',
                'translations.uk.name' => null,
            ]);
    }

    /**
     * P-43. Real HTTP requests, not `Livewire::test()` — the P-04 lesson
     * (a 403 for everyone survived 175 green Livewire-only tests).
     */
    public function test_the_create_form_opens_over_http_and_shows_the_slug_field(): void
    {
        $this->actingAs(User::factory()->staff()->create())
            ->get(CatalogueCategoryResource::getUrl('create'))
            ->assertOk()
            ->assertSee('Адреса (slug)');
    }

    public function test_the_edit_form_opens_over_http_and_shows_the_stored_slug(): void
    {
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true, 'slug' => 'palatki-http']);

        $this->actingAs(User::factory()->staff()->create())
            ->get(CatalogueCategoryResource::getUrl('edit', ['record' => $category]))
            ->assertOk()
            ->assertSee('Адреса (slug)')
            ->assertSee('palatki-http');
    }

    public function test_creating_a_category_with_an_empty_slug_fails_and_says_why_in_words(): void
    {
        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm(['slug' => '', 'is_active' => true])
            ->call('create')
            ->assertHasFormErrors(['slug' => 'required'])
            ->assertSee('Вкажіть адресу категорії: без неї категорія не матиме сторінки на сайті.');

        $this->assertSame(0, CatalogueCategory::count());
    }

    public function test_creating_a_category_saves_the_slug_as_typed(): void
    {
        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm(['slug' => 'novyi-rozdil', 'is_active' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('novyi-rozdil', CatalogueCategory::where('slug', 'novyi-rozdil')->value('slug'));
    }

    public function test_a_slug_already_used_by_another_category_is_refused_globally(): void
    {
        $parent = CatalogueCategory::create(['sort' => 1, 'is_active' => true, 'slug' => 'zainiato']);

        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm(['slug' => 'zainiato', 'parent_id' => $parent->id, 'is_active' => true])
            ->call('create')
            ->assertHasFormErrors(['slug' => 'unique'])
            ->assertSee('Така адреса вже є в іншої категорії');
    }

    public function test_saving_an_existing_category_without_touching_slug_keeps_it_byte_for_byte(): void
    {
        $category = CatalogueCategory::create(['sort' => 9, 'is_active' => true, 'slug' => 'Palatki_Old-1']);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $category->refresh();
        $this->assertSame('Palatki_Old-1', $category->slug);
        $this->assertSame(9, $category->sort);
    }

    public function test_an_existing_category_can_be_saved_under_its_own_slug_but_not_under_anothers(): void
    {
        CatalogueCategory::create(['sort' => 1, 'is_active' => true, 'slug' => 'first']);
        $second = CatalogueCategory::create(['sort' => 2, 'is_active' => true, 'slug' => 'second']);

        Livewire::test(EditCatalogueCategory::class, ['record' => $second->getRouteKey()])
            ->fillForm(['slug' => 'second'])->call('save')->assertHasNoFormErrors()
            ->fillForm(['slug' => 'first'])->call('save')->assertHasFormErrors(['slug' => 'unique']);

        $this->assertSame('second', $second->refresh()->slug);
    }

    public function test_the_edit_form_shows_the_category_picture(): void
    {
        Storage::fake('public');
        $category = CatalogueCategory::create(['slug' => 'p51-pic', 'sort' => 1, 'is_active' => true]);
        $image = CatalogueCategoryImage::create([
            'catalogue_category_id' => $category->id, 'path' => 'catalogue/categories/1/image_1.jpg',
            'original_filename' => 'palatki.jpg', 'ext' => 'jpg', 'width' => 200, 'height' => 91,
            'source' => 'derivative', 'legacy_id' => 1,
        ]);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->assertSee('Зображення')
            ->assertSeeHtml('fi-rental-catalogue-variants__category-image-img')
            ->assertSeeHtml(Storage::disk('public')->url($image->path))
            ->assertSee('оригінал втрачено');
    }

    public function test_the_edit_form_says_so_when_the_category_has_no_picture(): void
    {
        $category = CatalogueCategory::create(['slug' => 'p51-nopic', 'sort' => 1, 'is_active' => true]);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->assertSee('У категорії немає зображення.')
            ->assertDontSeeHtml('fi-rental-catalogue-variants__category-image-img');
    }
}
