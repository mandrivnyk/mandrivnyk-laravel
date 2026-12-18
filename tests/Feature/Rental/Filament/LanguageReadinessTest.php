<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Catalogue\LanguageReadiness;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\ListCatalogueProducts;
use App\Modules\Rental\Filament\Support\TranslationPresenceColumns;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Support\LanguageNames;
use Filament\Tables\Table;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-302: the language gaps as numbers on the product list, and the guard that
 * fails on a nameless ACTIVE record but not on a missing summary or description.
 *
 * P-675 (ADR 0041) widened the counting to every language of `config('locales.content')` and
 * kept the guard on the languages the storefront serves. The two are tested apart on purpose:
 * the one case that would have gone unnoticed is a guard that follows the counting and goes red
 * on all 151 products the day German is declared.
 */
class LanguageReadinessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    private int $legacy = 100;

    /** @param  array<string, array<string, string|null>>  $more  further languages, keyed by locale (P-675) */
    private function product(string $slug, bool $published, array $uk = [], array $ru = [], array $more = [], ?int $categoryId = null): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1, 'is_published' => $published, 'legacy_id' => $this->legacy++, 'catalogue_category_id' => $categoryId]);
        foreach (['uk' => $uk, 'ru' => $ru] + $more as $locale => $fields) {
            if ($fields !== null && $fields !== []) {
                CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => $locale] + $fields);
            }
        }

        return $p;
    }

    private function category(string $slug, bool $active, array $uk = [], array $ru = []): CatalogueCategory
    {
        $c = CatalogueCategory::create(['slug' => $slug, 'is_active' => $active, 'sort' => 0]);
        foreach (['uk' => $uk, 'ru' => $ru] as $locale => $fields) {
            if ($fields !== []) {
                CatalogueCategoryTranslation::create(['catalogue_category_id' => $c->id, 'locale' => $locale] + $fields);
            }
        }

        return $c;
    }

    public function test_the_counts_treat_a_missing_row_a_null_and_a_blank_as_the_same_lack_and_keep_unpublished_apart(): void
    {
        $this->product('full', true, ['name' => 'А', 'summary' => 'к', 'description' => 'о'], ['name' => 'Б', 'summary' => 'к', 'description' => 'о']);
        $this->product('no-uk-row', true, [], ['name' => 'Б', 'summary' => 'к', 'description' => 'о']);
        $this->product('blank', true, ['name' => 'А', 'summary' => '   ', 'description' => null], ['name' => 'Б']);
        $this->product('hidden', false, [], ['name' => 'Б']);

        $r = LanguageReadiness::report()['products'];

        $this->assertSame(3, $r['active']['total']);
        $this->assertSame(1, $r['active']['counts']['name']['uk']);
        $this->assertSame(0, $r['active']['counts']['name']['ru']);
        $this->assertSame(2, $r['active']['counts']['summary']['uk']);
        $this->assertSame(1, $r['active']['counts']['summary']['ru']);
        $this->assertSame(2, $r['active']['counts']['description']['uk']);
        $this->assertSame(1, $r['active']['counts']['description']['ru']);
        $this->assertSame(1, $r['inactive']['total']);
        $this->assertSame(1, $r['inactive']['counts']['name']['uk'], 'the unpublished one is counted apart, not mixed in');
        $this->assertSame(['no-uk-row'], $r['active']['nameless']->pluck('slug')->all());
    }

    public function test_categories_are_counted_by_the_active_flag(): void
    {
        $this->category('on', true, ['name' => 'А'], ['name' => 'Б', 'description' => 'о']);
        $this->category('off', false, [], []);

        $c = LanguageReadiness::report()['categories'];
        $this->assertSame(1, $c['active']['total']);
        $this->assertSame(0, $c['active']['counts']['name']['uk']);
        $this->assertSame(1, $c['active']['counts']['description']['uk']);
        $this->assertSame(0, $c['active']['counts']['description']['ru']);
        $this->assertSame(1, $c['inactive']['counts']['name']['ru']);
    }

    public function test_the_window_on_the_product_list_names_the_nameless_with_slug(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $p = $this->product('ballon-test', true, [], ['name' => 'Б']);
        $this->product('hidden-test', false, [], ['name' => 'Б']);

        $this->get(CatalogueProductResource::getUrl('index'))->assertOk()->assertSee('Мовна готовність');

        $html = Livewire::test(ListCatalogueProducts::class)
            ->mountAction('languageReadiness')
            ->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('data-language-readiness', $html);
        $this->assertStringContainsString("товар {$p->legacy_id}", $html);
        $this->assertStringContainsString('ballon-test', $html);
        // P-675: the name of the language is not declined into the sentence (a screenshot caught
        // «без Русский назви» the day the word started coming from the list of languages).
        $this->assertStringContainsString('немає назви — Українська', $html);
        $this->assertStringContainsString('Неопубліковані товари', $html);
        $this->assertStringNotContainsString('seo_title', $html);
    }

    public function test_the_guard_fails_on_an_active_product_without_a_name_in_either_language(): void
    {
        $this->product('ok', true, ['name' => 'А'], ['name' => 'Б']);
        $this->artisan('rental:catalogue:language-guard')->assertSuccessful();

        $this->product('no-ru', true, ['name' => 'А'], ['name' => '', 'summary' => 'x']);
        $this->artisan('rental:catalogue:language-guard')->assertFailed();
    }

    public function test_the_guard_fails_on_an_active_category_without_a_name(): void
    {
        $this->category('c', true, ['name' => 'А'], ['name' => '  ']);
        $this->artisan('rental:catalogue:language-guard')->assertFailed();
    }

    public function test_the_guard_does_not_fail_on_a_missing_summary_description_or_on_the_inactive(): void
    {
        $this->product('names-only', true, ['name' => 'А'], ['name' => 'Б']);
        $this->product('hidden', false, [], []);
        $this->category('c', true, ['name' => 'А'], ['name' => 'Б']);
        $this->category('c-off', false, [], []);

        $this->artisan('rental:catalogue:language-guard')->assertSuccessful();
    }

    public function test_the_counts_cover_every_declared_language_and_german_starts_entirely_missing(): void
    {
        $this->product('full', true, ['name' => 'А', 'summary' => 'к', 'description' => 'о'], ['name' => 'Б', 'summary' => 'к', 'description' => 'о']);
        $this->product('with-german', true, ['name' => 'А'], ['name' => 'Б'], ['de' => ['name' => 'Zelt']]);

        $r = LanguageReadiness::report()['products'];

        $this->assertSame((array) config('locales.content'), array_keys($r['active']['counts']['name']));
        $this->assertSame(1, $r['active']['counts']['name']['de'], 'one of the two has a German name');
        $this->assertSame(2, $r['active']['counts']['name']['en'], 'nothing has an English one yet');
        $this->assertSame(2, $r['active']['counts']['summary']['de']);
    }

    /**
     * P-676 made this the sharp edge it was written for: German is now a SERVED language, and for
     * one commit `guardLocales()` read the served set - which would have failed the guard on every
     * record in the catalogue. The guard watches the languages with pages of their own.
     */
    public function test_a_missing_german_name_is_counted_but_is_not_a_guard_failure(): void
    {
        $this->assertContains('de', (array) config('sites.locales') === [] ? [] : array_keys((array) config('sites.locales')), 'German is served');
        $this->assertNotContains('de', LanguageReadiness::guardLocales(), 'and still not guarded');

        $this->product('no-german', true, ['name' => 'А'], ['name' => 'Б']);
        $this->category('c', true, ['name' => 'А'], ['name' => 'Б']);

        $this->assertSame(1, LanguageReadiness::report()['products']['active']['counts']['name']['de']);
        $this->assertSame([], LanguageReadiness::namelessActive()->all(), 'the queue of the guard stays empty');
        $this->artisan('rental:catalogue:language-guard')->assertSuccessful();
    }

    public function test_the_progress_by_category_says_how_many_of_how_many_and_puts_the_most_left_on_top(): void
    {
        $easy = $this->category('easy', true, ['name' => 'Легкий'], ['name' => 'Лёгкий']);
        $hard = $this->category('hard', true, ['name' => 'Важкий'], ['name' => 'Тяжёлый']);

        // Two products, one of them German, in the category that is nearly done.
        $this->product('e1', true, ['name' => 'А'], ['name' => 'Б'], ['de' => ['name' => 'Zelt'], 'en' => ['name' => 'Tent']], $easy->id);
        $this->product('e2', true, ['name' => 'А'], ['name' => 'Б'], ['de' => ['name' => 'Zelt'], 'en' => ['name' => 'Tent']], $easy->id);
        // Three with nothing but the two older languages.
        foreach (['h1', 'h2', 'h3'] as $slug) {
            $this->product($slug, true, ['name' => 'А'], ['name' => 'Б'], [], $hard->id);
        }
        // One unpublished: the screen is about what the storefront shows.
        $this->product('h-hidden', false, ['name' => 'А'], ['name' => 'Б'], [], $hard->id);

        $rows = collect(LanguageReadiness::report()['byCategory'])->keyBy('label');

        $this->assertSame(['Важкий', 'Легкий'], array_column(LanguageReadiness::report()['byCategory'], 'label'), 'the most left to do comes first');
        $this->assertSame(3, $rows['Важкий']['total'], 'the unpublished one is not in it');
        $this->assertSame(0, $rows['Важкий']['named']['de']);
        $this->assertSame(3, $rows['Важкий']['named']['uk']);
        $this->assertSame(2, $rows['Легкий']['named']['de']);
        $this->assertSame(2, $rows['Легкий']['named']['en']);
    }

    public function test_products_without_a_category_are_a_row_of_their_own_and_empty_categories_are_not_rows(): void
    {
        $this->category('empty', true, ['name' => 'Порожній'], ['name' => 'Пустой']);
        $this->product('loose', true, ['name' => 'А'], ['name' => 'Б']);

        $labels = array_column(LanguageReadiness::report()['byCategory'], 'label');

        $this->assertSame(['— без категорії —'], $labels);
    }

    public function test_the_window_shows_a_column_per_language_and_the_progress_by_category(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $c = $this->category('tents', true, ['name' => 'Намети'], ['name' => 'Палатки']);
        $this->product('alfa', true, ['name' => 'Альфа'], ['name' => 'Альфа'], ['de' => ['name' => 'Alfa']], $c->id);

        $html = Livewire::test(ListCatalogueProducts::class)
            ->mountAction('languageReadiness')
            ->instance()->getMountedAction()->getModalContent()->render();

        foreach (LanguageNames::content() as $locale => $endonym) {
            $this->assertStringContainsString('data-locale="'.$locale.'"', $html, $endonym.' has no column');
            $this->assertStringContainsString($endonym, $html);
        }
        $this->assertStringContainsString('data-readiness-by-category', $html);
        $this->assertStringContainsString('Намети', $html);
        $this->assertStringContainsString('1 з 1', $html, 'the German name of the one product');
        $this->assertStringContainsString('0 з 1', $html, 'and nothing in English');
    }

    public function test_the_list_has_a_tick_per_language_and_hides_the_ones_the_storefront_does_not_serve(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $this->product('alfa', true, ['name' => 'Альфа'], ['name' => 'Альфа'], ['de' => ['name' => 'Alfa']]);

        $table = Livewire::test(ListCatalogueProducts::class);

        // Only what stands on the screen can be asserted as rendered; the hidden ones are checked
        // below by their own flag, which is the thing that hides them.
        foreach (LanguageReadiness::guardLocales() as $locale) {
            $table->assertCanRenderTableColumn(TranslationPresenceColumns::name($locale));
        }

        $columns = CatalogueProductResource::table(app(Table::class, ['livewire' => $table->instance()]))->getColumns();

        // Served languages stand on the screen; the rest are a click away, so the list keeps its width.
        $this->assertFalse($columns[TranslationPresenceColumns::name('uk')]->isToggledHiddenByDefault());
        $this->assertFalse($columns[TranslationPresenceColumns::name('ru')]->isToggledHiddenByDefault());
        $this->assertTrue($columns[TranslationPresenceColumns::name('de')]->isToggledHiddenByDefault());
        $this->assertTrue($columns[TranslationPresenceColumns::name('en')]->isToggledHiddenByDefault());
    }

    public function test_the_filter_finds_what_is_missing_in_a_named_language(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $german = $this->product('with-german', true, ['name' => 'А'], ['name' => 'Б'], ['de' => ['name' => 'Zelt']]);
        $without = $this->product('without-german', true, ['name' => 'А'], ['name' => 'Б']);

        Livewire::test(ListCatalogueProducts::class)
            ->filterTable('missing_translation', 'de')
            ->assertCanSeeTableRecords([$without])
            ->assertCanNotSeeTableRecords([$german]);
    }
}
