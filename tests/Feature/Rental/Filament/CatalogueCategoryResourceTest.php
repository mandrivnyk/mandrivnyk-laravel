<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\CreateCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\EditCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\ListCatalogueCategories;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
                'sort' => 3,
                'is_active' => true,
                'translations' => [
                    'uk' => ['name' => 'Намети'],
                    'ru' => ['name' => 'Палатки'],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = CatalogueCategory::where('sort', 3)->firstOrFail();
        $this->assertSame('Намети', CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'uk')->value('name'));
        $this->assertSame('Палатки', CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'ru')->value('name'));
    }

    public function test_creating_a_category_without_a_ukrainian_name_does_not_create_a_blank_uk_translation(): void
    {
        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm([
                'sort' => 4,
                'is_active' => true,
                'translations' => [
                    'ru' => ['name' => 'Рюкзаки'],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = CatalogueCategory::where('sort', 4)->firstOrFail();
        $this->assertNull(CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'uk')->first());
    }

    public function test_editing_a_category_does_not_lose_its_existing_translations(): void
    {
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true]);
        CatalogueCategoryTranslation::create(['catalogue_category_id' => $category->id, 'locale' => 'ru', 'name' => 'Палатки']);
        CatalogueCategoryTranslation::create(['catalogue_category_id' => $category->id, 'locale' => 'uk', 'name' => 'Намети']);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm(['sort' => 7])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(7, $category->fresh()->sort);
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
}
