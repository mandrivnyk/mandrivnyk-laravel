<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\CreateCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\EditCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\ListCatalogueCategories;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use Filament\Schemas\Components\Section;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-113-category-form-layout.md: the category screen says which
 * category it is — title, order of blocks, case of the labels — and shows
 * the `seo_keywords` that P-90 brought.
 */
class CatalogueCategoryFormLayoutTest extends TestCase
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

        $this->actingAs(User::factory()->staff()->create());
    }

    private function category(?string $uk, ?string $ru, string $slug = 'p113'): CatalogueCategory
    {
        $category = CatalogueCategory::create(['slug' => $slug, 'sort' => 1, 'is_active' => true]);

        foreach (['uk' => $uk, 'ru' => $ru] as $locale => $name) {
            if ($name !== null) {
                CatalogueCategoryTranslation::create(['catalogue_category_id' => $category->id, 'locale' => $locale, 'name' => $name]);
            }
        }

        return $category;
    }

    private function editUrl(CatalogueCategory $category): string
    {
        return CatalogueCategoryResource::getUrl('edit', ['record' => $category]);
    }

    public function test_the_edit_title_is_the_category_name_over_http(): void
    {
        $category = $this->category('Прокат наметів', 'Прокат палаток');

        $html = $this->get($this->editUrl($category))->assertOk()->getContent();

        // P-670: the Ukrainian name is the one `categoryLabel()` prefers now; the Russian one is what
        // a category without it falls back to (the test below).
        $this->assertMatchesRegularExpression('#<h1[^>]*>\s*Прокат наметів\s*</h1>#u', $html);
        $this->assertStringNotContainsString('Змінити Категорія', $html);
    }

    public function test_a_category_without_a_russian_name_is_titled_by_the_ukrainian_one(): void
    {
        $category = $this->category('Прокат наметів', null);

        $this->assertSame('Прокат наметів', Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])->instance()->getTitle());
    }

    public function test_a_category_without_any_name_is_titled_by_its_number_and_does_not_fail(): void
    {
        $category = $this->category(null, null);

        $this->get($this->editUrl($category))->assertOk();
        $this->assertSame("#{$category->id}", Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])->instance()->getTitle());
    }

    public function test_a_new_category_keeps_an_ordinary_title_in_the_accusative(): void
    {
        $html = $this->get(CatalogueCategoryResource::getUrl('create'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<h1[^>]*>\s*Створити категорію\s*</h1>#u', $html);
        $this->assertStringNotContainsString('Створити Категорія', $html);
    }

    public function test_the_buttons_say_category_in_the_accusative(): void
    {
        Livewire::test(ListCatalogueCategories::class)->assertSee('Створити категорію')->assertDontSee('Створити категорія');

        $category = $this->category('Намети', 'Палатки');
        // Modal content loads lazily, so ask the action for its heading.
        $heading = Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->instance()->getAction('delete')->getModalHeading();
        $this->assertSame('Видалити категорію', $heading);
    }

    public function test_the_language_tabs_come_first_then_the_main_block_and_the_picture_last(): void
    {
        $category = $this->category('Намети', 'Палатки');

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->assertSeeInOrder(['Українська', 'Назва', 'Основне', 'Батьківська категорія', 'Зображення']);

        $names = Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->instance()->getSchema('form')->getComponents();

        $this->assertSame(
            ['Tabs', 'Основне', 'Зображення'],
            collect($names)->map(fn ($c) => $c instanceof Section ? $c->getHeading() : class_basename($c))->all(),
        );
    }

    public function test_seo_keywords_are_in_both_language_tabs_and_are_saved_and_read(): void
    {
        $category = $this->category('Намети', 'Палатки');

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->assertSee('SEO-ключові слова')
            ->fillForm(['translations' => [
                'uk' => ['seo_keywords' => 'намети, прокат'],
                'ru' => ['seo_keywords' => 'палатки, прокат'],
            ]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('намети, прокат', CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'uk')->value('seo_keywords'));
        $this->assertSame('палатки, прокат', CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'ru')->value('seo_keywords'));

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->assertFormSet([
                'translations.uk.seo_keywords' => 'намети, прокат',
                'translations.ru.seo_keywords' => 'палатки, прокат',
            ]);
    }

    /**
     * P-654 (the owner, 03.12): the short name of a section is withdrawn, so the field it was typed in
     * is off this form. P-620 put it here on 04.11; he has taken the feature back whole, and a field left
     * standing over a dropped column is the way a withdrawal half-happens. The storefront's side of it is
     * tests/Feature/Sites/CategoryNamesInFullTest.
     */
    public function test_there_is_no_short_name_field_on_the_form_any_more(): void
    {
        $category = $this->category('Прокат наметів', 'Прокат палаток');

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->assertSuccessful()
            ->assertDontSee('Коротка назва')
            ->assertFormFieldDoesNotExist('translations.uk.short_name')
            ->assertFormFieldDoesNotExist('translations.ru.short_name');
    }

    public function test_existing_keywords_survive_opening_and_saving_the_form_byte_for_byte(): void
    {
        $uk = "намети,  прокат ,\nтуристичні намети";
        $ru = 'палатки, прокат, «туристические»';
        $category = $this->category('Намети', 'Палатки');
        CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'uk')->update(['seo_keywords' => $uk]);
        CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'ru')->update(['seo_keywords' => $ru]);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($uk, CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'uk')->value('seo_keywords'));
        $this->assertSame($ru, CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'ru')->value('seo_keywords'));
    }

    public function test_the_name_is_still_required_once_any_other_field_of_the_language_is_filled(): void
    {
        foreach (['summary', 'seo_title', 'seo_description', 'seo_keywords'] as $field) {
            Livewire::test(CreateCatalogueCategory::class)
                ->fillForm([
                    'slug' => "req-{$field}",
                    'sort' => 1,
                    'translations' => ['uk' => [$field => 'щось']],
                ])
                ->call('create')
                ->assertHasFormErrors(['translations.uk.name']);
        }
    }
}
