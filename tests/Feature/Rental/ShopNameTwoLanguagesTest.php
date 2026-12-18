<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Support\LanguageNames;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-108-settings-two-languages.md: the shop name is kept in uk and ru;
 * the other four settings stay one value each.
 */
class ShopNameTwoLanguagesTest extends TestCase
{
    use RefreshDatabase;

    private const RU = 'Туристический прокат Mandrivnyk';

    public function test_the_existing_name_lands_in_russian_and_ukrainian_is_empty_not_copied(): void
    {
        $rows = DB::table('rental_shop_setting_translations')->get();

        // P-549: the Ukrainian row exists now - it carries the Ukrainian terms of the header - and has NO name.
        $this->assertSame(['ru', 'uk'], $rows->pluck('locale')->sort()->values()->all());
        $this->assertSame(self::RU, $rows->firstWhere('locale', 'ru')->name);
        $this->assertNull($rows->firstWhere('locale', 'uk')->name);

        $row = RentalShopSetting::current();
        $this->assertSame(self::RU, $row->nameIn('ru'));
        $this->assertNull($row->nameIn('uk'));
    }

    public function test_the_empty_ukrainian_name_shows_empty_on_the_screen_not_the_russian_one(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)
            ->assertFormSet(['name_uk' => null, 'name_ru' => self::RU]);
    }

    public function test_saving_with_ukrainian_empty_keeps_it_empty_and_typing_it_stores_it_separately(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)->call('save')->assertHasNoFormErrors();
        $this->assertNull(RentalShopSetting::current()->nameIn('uk'));
        $this->assertSame(2, DB::table('rental_shop_setting_translations')->count()); // P-549: ru, and uk for its terms

        Livewire::test(ShopSettings::class)
            ->fillForm(['name_uk' => 'Туристичний прокат Mandrivnyk'])->call('save')->assertHasNoFormErrors();
        $row = RentalShopSetting::current();
        $this->assertSame('Туристичний прокат Mandrivnyk', $row->nameIn('uk'));
        $this->assertSame(self::RU, $row->nameIn('ru'));

        Livewire::test(ShopSettings::class)
            ->fillForm(['name_uk' => ''])->call('save');
        $this->assertNull(RentalShopSetting::current()->nameIn('uk'), 'clearing the field clears the name');
        $this->assertSame(2, DB::table('rental_shop_setting_translations')->count(), 'P-549: the row stays, it holds the terms');
    }

    public function test_the_other_four_settings_were_not_split_by_language(): void
    {
        $this->assertSame(['id', 'rental_shop_setting_id', 'locale', 'name', 'created_at', 'updated_at', 'terms_delivery', 'terms_payment'], // P-549: the terms of the header, per locale
            Schema::getColumnListing('rental_shop_setting_translations'));

        foreach (['phone', 'sender_email', 'hours_mode', 'hours_days', 'hours_from', 'hours_to', 'order_number_format'] as $column) {
            $this->assertTrue(Schema::hasColumn('rental_shop_settings', $column), "$column stays a column of the settings row");
        }

        $this->actingAs(User::factory()->fullAccess()->create());
        $keys = array_keys(Livewire::test(ShopSettings::class)->get('data'));
        sort($keys);
        // P-674: the per-language keys are built from `config('locales.content')` - the point of this
        // assertion is that EVERYTHING ELSE is one value, not a pair, and that stands whatever the
        // languages are. Spelling them out here would make the guard say «uk and ru» for ever.
        $perLanguage = [];
        foreach (array_keys(LanguageNames::content()) as $locale) {
            $perLanguage[] = 'name_'.$locale;
            $perLanguage[] = 'terms_delivery_'.$locale;
            $perLanguage[] = 'terms_payment_'.$locale;
        }
        $expected = array_merge(
            ['blocked_dates', 'brand_mark', 'deposit_document_percent', 'deposit_documents', 'deposit_forms', 'hours_days', 'hours_from', 'hours_mode', 'hours_to', 'list_grid', 'order_number_format', 'phone', 'sender_email', 'term_days_place', 'term_format', 'term_repeat', 'term_tones', 'weekend_enabled'],
            $perLanguage,
        );
        sort($expected);
        $this->assertSame(
            $expected,
            $keys,
            'only the name and the terms of the header stand per language (P-149 adds the three deposit settings, P-285 the two of the term, P-286 the lines of the lists, P-287 the tick and the choice of the term, one value each, P-404 the closed days, P-548 the mark of the header, P-549 the lines of the terms of the header, P-674 the languages themselves)'
        );
        $this->assertSame(2, DB::table('rental_shop_setting_translations')->count());
    }
}
