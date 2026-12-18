<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\Pages\EditCatalogueProduct;
use App\Modules\Rental\Models\CatalogueProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-655 (the owner, 04.12): «Комплектація» is a field of the product form, one per language, and what is
 * typed into it is saved.
 *
 * It stands beside «Опис» and before «Прокатна довідка» on purpose. Those three are now three texts of one
 * product and it must be plain which is which: the description is prose, the kit is what comes in the bag,
 * and the reference line belongs to the legacy and is rewritten by every import (ADR 0029). The helper text
 * of the legacy's field used to say «Комплектація, характеристики, умови видачі» - it said the new field's
 * word while the new field did not exist, and this card takes that word back out of it.
 */
class CatalogueProductKitFieldTest extends TestCase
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
    }

    private function tent(): CatalogueProduct
    {
        $product = CatalogueProduct::create(['slug' => 'p655-tent', 'is_rentable' => true, 'servicing_days' => 1]);
        $product->translations()->create(['locale' => 'uk', 'name' => 'Намет Alfa 3+1']);
        $product->translations()->create(['locale' => 'ru', 'name' => 'Палатка Alfa 3+1']);

        return $product;
    }

    public function test_the_form_has_a_kit_field_in_both_languages_and_saves_what_is_typed(): void
    {
        $product = $this->tent();

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getKey()])
            ->assertFormFieldExists('translations.uk.kit')
            ->assertFormFieldExists('translations.ru.kit')
            ->fillForm([
                'translations.uk.kit' => '2 дуги у чохлі, 18 кілочків у чохлі',
                'translations.ru.kit' => '2 дуги в чехле, 18 колышков в чехле',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $product->refresh();
        $this->assertSame('2 дуги у чохлі, 18 кілочків у чохлі', $product->translations->firstWhere('locale', 'uk')->kit);
        $this->assertSame('2 дуги в чехле, 18 колышков в чехле', $product->translations->firstWhere('locale', 'ru')->kit);
    }

    public function test_the_kit_is_read_back_into_the_form_and_can_be_emptied_again(): void
    {
        $product = $this->tent();
        $product->translations()->where('locale', 'uk')->update(['kit' => 'Намет, дуги, кілочки']);

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->getKey()])
            ->assertFormSet(['translations.uk.kit' => 'Намет, дуги, кілочки'])
            ->fillForm(['translations.uk.kit' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        // Emptied is a normal state: the storefront then shows no tab, and the row keeps its name.
        $this->assertNull($product->fresh()->translations->firstWhere('locale', 'uk')->kit);
    }

    public function test_a_kit_typed_alone_still_asks_for_the_name_of_its_language(): void
    {
        // The `required_with` rule of «Назва» names every text of the group: a language whose only filled
        // field is the kit would otherwise be saved as a translation with no name.
        $product = $this->tent();
        $product->translations()->where('locale', 'uk')->delete();

        Livewire::test(EditCatalogueProduct::class, ['record' => $product->fresh()->getKey()])
            ->fillForm(['translations.uk.kit' => 'Намет, дуги, кілочки'])
            ->call('save')
            ->assertHasFormErrors(['translations.uk.name']);
    }

    public function test_the_legacy_reference_field_no_longer_claims_the_word_the_new_field_owns(): void
    {
        $this->tent();

        $html = Livewire::test(EditCatalogueProduct::class, ['record' => CatalogueProduct::first()->getKey()])->html();

        $this->assertStringContainsString('Комплектація', $html, 'the new field is labelled');
        $this->assertStringContainsString('Прокатна довідка', $html, 'and the legacy one keeps its own label');
        $this->assertStringNotContainsString('Комплектація, характеристики, умови видачі', $html, 'but not its old hint');
    }
}
