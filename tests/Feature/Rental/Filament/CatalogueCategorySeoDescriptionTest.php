<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\CreateCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\EditCatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use Filament\Forms\Components\Field;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * docs/tasks/P-131-glued-field-name.md: "SEO-опис" was declared under two
 * state paths glued by a comma, so what was typed went nowhere and what was
 * stored was never shown.
 */
class CatalogueCategorySeoDescriptionTest extends TestCase
{
    use RefreshDatabase;

    private const FIELDS = ['summary', 'description', 'seo_title', 'seo_description', 'seo_keywords'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->staff()->create());
    }

    private function category(string $slug = 'p131'): CatalogueCategory
    {
        $category = CatalogueCategory::create(['slug' => $slug, 'sort' => 1, 'is_active' => true]);

        foreach (['uk' => 'Намети', 'ru' => 'Палатки'] as $locale => $name) {
            CatalogueCategoryTranslation::create(['catalogue_category_id' => $category->id, 'locale' => $locale, 'name' => $name]);
        }

        return $category;
    }

    private function stored(CatalogueCategory $category, string $locale, string $field): ?string
    {
        return CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', $locale)->value($field);
    }

    public function test_no_field_of_the_form_is_named_with_a_comma(): void
    {
        $category = $this->category();

        $page = Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])->instance();
        $fields = collect($page->getSchema('form')->getFlatComponents())->filter(fn ($c) => $c instanceof Field);

        // Guard against an empty walk: 6 fields x 2 languages + the main block.
        $this->assertGreaterThanOrEqual(12, $fields->count());

        foreach ($fields as $field) {
            $this->assertStringNotContainsString(',', $field->getName(), 'glued field name: '.$field->getName());
        }
    }

    public function test_seo_description_is_saved_and_read_back_in_both_languages(): void
    {
        $category = $this->category();

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->fillForm(['translations' => [
                'uk' => ['seo_description' => 'Опис для пошуку'],
                'ru' => ['seo_description' => 'Описание для поиска'],
            ]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Опис для пошуку', $this->stored($category, 'uk', 'seo_description'));
        $this->assertSame('Описание для поиска', $this->stored($category, 'ru', 'seo_description'));

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->assertFormSet([
                'translations.uk.seo_description' => 'Опис для пошуку',
                'translations.ru.seo_description' => 'Описание для поиска',
            ]);
    }

    public function test_an_imported_seo_description_is_shown_in_the_form_before_any_edit(): void
    {
        $category = $this->category();
        CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'uk')->update(['seo_description' => 'Привезений опис']);
        CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'ru')->update(['seo_description' => 'Привезённое описание']);

        $component = Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()]);
        $component->assertFormSet([
            'translations.uk.seo_description' => 'Привезений опис',
            'translations.ru.seo_description' => 'Привезённое описание',
        ]);

        // And the rendered textarea is bound to that path, which is what the
        // glued name broke (wire:model.live? is on the exact state path).
        $component->assertSeeHtml('data.translations.uk.seo_description"')
            ->assertSeeHtml('data.translations.ru.seo_description"');
    }

    public function test_an_imported_seo_description_survives_an_untouched_save(): void
    {
        $category = $this->category();
        CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'uk')->update(['seo_description' => "Привезений\nопис"]);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])->call('save')->assertHasNoFormErrors();

        $this->assertSame("Привезений\nопис", $this->stored($category, 'uk', 'seo_description'));
    }

    public function test_seo_description_and_keywords_do_not_overwrite_each_other(): void
    {
        $category = $this->category();

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getKey()])
            ->fillForm(['translations' => ['uk' => ['seo_description' => 'опис', 'seo_keywords' => 'ключі']]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('опис', $this->stored($category, 'uk', 'seo_description'));
        $this->assertSame('ключі', $this->stored($category, 'uk', 'seo_keywords'));
    }

    public function test_seo_description_is_saved_on_create_too(): void
    {
        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm(['slug' => 'p131-new', 'sort' => 1, 'translations' => ['uk' => ['name' => 'Нова', 'seo_description' => 'Опис нової']]])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = CatalogueCategory::where('slug', 'p131-new')->firstOrFail();
        $this->assertSame('Опис нової', $this->stored($category, 'uk', 'seo_description'));
    }

    public function test_the_edit_screen_shows_the_stored_seo_description_over_http(): void
    {
        $category = $this->category();
        CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'uk')->update(['seo_description' => 'Видно по HTTP']);

        $html = $this->get(CatalogueCategoryResource::getUrl('edit', ['record' => $category]))
            ->assertOk()
            ->assertSee('SEO-опис')
            ->getContent();

        // A textarea's value is not in its markup: Livewire carries it in the
        // snapshot (JSON, \u-escaped, then HTML-escaped), and the field is
        // bound by wire:model to its own state path.
        $snapshot = html_entity_decode($html);
        $this->assertStringContainsString(trim(json_encode('Видно по HTTP'), '"'), $snapshot);
        $this->assertMatchesRegularExpression('/<textarea[^>]*wire:model[^>]*="data\.translations\.uk\.seo_description"/', $html);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function fieldsAndLocales(): array
    {
        $cases = [];
        foreach (['uk', 'ru'] as $locale) {
            foreach (self::FIELDS as $field) {
                $cases["{$locale}.{$field}"] = [$locale, $field];
            }
        }

        return $cases;
    }

    /**
     * Provider: fieldsAndLocales.
     */
    #[DataProvider('fieldsAndLocales')]
    public function test_a_filled_field_without_a_name_is_rejected_and_with_a_name_passes(string $locale, string $field): void
    {
        // Rejected: no name, this one field filled, nothing stored.
        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm(['slug' => "rej-{$locale}-{$field}", 'sort' => 1, 'translations' => [$locale => [$field => 'щось']]])
            ->call('create')
            ->assertHasFormErrors(["translations.{$locale}.name"]);

        $this->assertSame(0, CatalogueCategory::where('slug', "rej-{$locale}-{$field}")->count());

        // Other side: the same field with a name goes through and is stored.
        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm(['slug' => "ok-{$locale}-{$field}", 'sort' => 1, 'translations' => [$locale => ['name' => 'Назва', $field => 'щось']]])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = CatalogueCategory::where('slug', "ok-{$locale}-{$field}")->firstOrFail();
        $this->assertSame('щось', $this->stored($category, $locale, $field));
    }

    public function test_an_empty_language_group_is_still_allowed_and_creates_no_row(): void
    {
        Livewire::test(CreateCatalogueCategory::class)
            ->fillForm(['slug' => 'p131-empty', 'sort' => 1, 'translations' => ['uk' => ['name' => 'Тільки укр']]])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = CatalogueCategory::where('slug', 'p131-empty')->firstOrFail();
        $this->assertSame(0, CatalogueCategoryTranslation::where('catalogue_category_id', $category->id)->where('locale', 'ru')->count());
    }
}
