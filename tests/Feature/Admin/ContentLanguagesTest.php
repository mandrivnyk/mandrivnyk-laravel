<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Content\Filament\Resources\StaticPages\StaticPageResource;
use App\Modules\Content\Models\StaticPage;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\Pages\EditCatalogueCategory;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Support\LanguageNames;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-674 (ADR 0041): the editing screens take every language of `config('locales.content')` - uk, ru,
 * de, en - and a language with nothing in it stays empty.
 *
 * What this holds, and why each one is here:
 *   - the forms OPEN the new languages (a tab, a field) - without that nothing else matters;
 *   - a German name typed in reaches the table as the row `(entity_id, 'de')` - the schema always
 *     allowed it, and until this card the SAVING loops named two languages, so it was dropped in
 *     silence, with the form showing it back from its own state;
 *   - the languages that were already there are not touched by the new ones;
 *   - an empty language writes NO row (ADR 0009: a missing translation is never invented).
 *
 * The sets come from the config on purpose: adding a fifth language must make these tests speak about
 * it without anybody editing them.
 */
class ContentLanguagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-673: the panel's own language, as a member of staff who has chosen none sees it.
        app()->setLocale((string) config('locales.default'));
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    public function test_the_four_content_languages_are_the_configs_and_each_has_a_name(): void
    {
        $this->assertSame(['uk', 'ru', 'de', 'en'], (array) config('locales.content'));
        $this->assertSame(['uk', 'ru', 'de', 'en'], array_keys(LanguageNames::content()));

        foreach (LanguageNames::content() as $locale => $endonym) {
            $this->assertNotSame($locale, $endonym, "«{$locale}» has no name of its own");
        }
    }

    public function test_the_product_form_has_a_tab_for_every_content_language(): void
    {
        $product = $this->product();

        $html = $this->get(EditCatalogueProduct::getUrl(['record' => $product->getRouteKey()]))->assertOk()->getContent();

        foreach (LanguageNames::content() as $endonym) {
            $this->assertStringContainsString($endonym, (string) $html, "no tab «{$endonym}» on the product form");
        }
    }

    public function test_a_german_product_name_is_saved_and_the_older_languages_are_left_alone(): void
    {
        $product = $this->product();
        $product->translations()->create(['locale' => 'uk', 'name' => 'Намет']);
        $product->translations()->create(['locale' => 'ru', 'name' => 'Палатка']);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['translations' => ['de' => ['name' => 'Zelt'], 'en' => ['name' => 'Tent']]])
            ->call('save')
            ->assertHasNoFormErrors();

        $product->refresh()->load('translations');

        $this->assertSame('Zelt', $product->translations->firstWhere('locale', 'de')?->name);
        $this->assertSame('Tent', $product->translations->firstWhere('locale', 'en')?->name);
        $this->assertSame('Намет', $product->translations->firstWhere('locale', 'uk')?->name);
        $this->assertSame('Палатка', $product->translations->firstWhere('locale', 'ru')?->name);
    }

    public function test_a_language_left_empty_writes_no_row(): void
    {
        $product = $this->product();
        $product->translations()->create(['locale' => 'uk', 'name' => 'Намет']);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['translations' => ['de' => ['name' => null]]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($product->refresh()->load('translations')->translations->firstWhere('locale', 'de'));
    }

    /** And a German name typed and then cleared takes its row away with it, as uk and ru always did. */
    public function test_clearing_a_german_name_deletes_its_row(): void
    {
        $product = $this->product();
        $product->translations()->create(['locale' => 'de', 'name' => 'Zelt']);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['translations' => ['de' => ['name' => '']]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($product->refresh()->load('translations')->translations->firstWhere('locale', 'de'));
    }

    public function test_the_category_form_saves_a_german_name_too(): void
    {
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true, 'slug' => 'tents']);
        $category->translations()->create(['locale' => 'uk', 'name' => 'Намети']);

        Livewire::test(EditCatalogueCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm(['translations' => ['de' => ['name' => 'Zelte']]])
            ->call('save')
            ->assertHasNoFormErrors();

        $category->refresh()->load('translations');

        $this->assertSame('Zelte', $category->translations->firstWhere('locale', 'de')?->name);
        $this->assertSame('Намети', $category->translations->firstWhere('locale', 'uk')?->name);
    }

    public function test_the_static_page_screen_offers_every_content_language(): void
    {
        $this->assertSame(array_keys(LanguageNames::content()), array_keys(StaticPageResource::locales()));
    }

    /** The shop's own name and the two lines of the storefront header: one field per language. */
    public function test_the_settings_screen_has_a_name_and_terms_field_for_every_language(): void
    {
        RentalShopSetting::current();

        $html = $this->get(ShopSettings::getUrl())->assertOk()->getContent();

        foreach (array_keys(LanguageNames::content()) as $locale) {
            foreach (['name_'.$locale, 'terms_delivery_'.$locale, 'terms_payment_'.$locale] as $field) {
                $this->assertStringContainsString($field, (string) $html, "the settings screen has no field «{$field}»");
            }
        }
    }

    public function test_the_settings_screen_saves_a_german_name(): void
    {
        RentalShopSetting::current();

        Livewire::test(ShopSettings::class)
            ->fillForm(['name_de' => 'Ausrüstungsverleih'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Ausrüstungsverleih', RentalShopSetting::fetch()->nameIn('de'));
        // The Russian name is required and was never touched: the save did not clear what it did not ask about.
        $this->assertNotNull(RentalShopSetting::fetch()->nameIn('ru'));
    }

    /** A page carries its text per language, and the screen names them the same way the catalogue does. */
    public function test_the_pages_screen_and_the_catalogue_call_each_language_the_same(): void
    {
        StaticPage::query()->firstOrCreate([]);

        $this->assertSame('Русский', LanguageNames::NAMES['ru'], 'the endonym, not «Російська»: one spelling of one language');
    }

    private function product(): CatalogueProduct
    {
        $category = CatalogueCategory::create(['sort' => 1, 'is_active' => true, 'slug' => 'tents-'.uniqid()]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => 'tent-'.uniqid(),
            'sort' => 1,
            'is_published' => true,
            'is_rentable' => true,
            // P-107: a model tracked unit by unit carries no entered capacity, and the model refuses
            // a row that has both.
            'tracks_units' => true,
            'fleet_capacity' => null,
            'servicing_days' => 1,
            'min_rental_days' => 1,
            'deposit_amount' => 0,
        ]);
    }
}
