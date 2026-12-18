<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalShopSettingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-549: two of the three lines of the storefront header (delivery, payment) are the owner's - four fields on the settings
 * screen (a line per language), kept beside the name in the translations table, journalled like every other setting. The
 * third (pickup) is the location's address, not a setting: Sites/HeaderSaysTheTermsTest holds that and that the header
 * shows all three. This is the screen and the table.
 */
class ShopSettingsHeaderTermsTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    /** @return list<string> the lines of the header's list of terms, minus the pickup one (it is not a setting) */
    /** P-619: the home page wears the owner's SOLAR theme; this reads the storefront's own header, which
     * every other page still has. */
    // P-626: the cart wears the SOLAR theme now, as the home, the category and the product already do. What
    // is read here is the STOREFRONT's header, so the page is one that still wears it.
    private function header(string $path = '/favourites/'): array
    {
        $response = $this->get($this->at($path))->assertOk();
        preg_match_all('~<ul class="shop-terms">.*?</ul>~s', $response->getContent(), $list);
        preg_match_all('~<li>(.*?)</li>~s', implode('', $list[0]), $items);

        return array_map(fn (string $item) => html_entity_decode(trim($item)), $items[1]);
    }

    public function test_the_screen_opens_over_http_with_the_four_fields_filled_with_the_words_of_the_live_site(): void
    {
        $html = $this->actingAs(User::factory()->fullAccess()->create())
            ->get(ShopSettings::getUrl())->assertOk()->getContent();

        foreach (['terms_delivery_uk', 'terms_delivery_ru', 'terms_payment_uk', 'terms_payment_ru'] as $field) {
            $this->assertStringContainsString('data.'.$field, $html, $field);
        }
        $this->assertStringNotContainsString('terms_pickup', $html, 'the pickup town is the location\'s, not a field here');
        $this->assertStringContainsString('Умови в шапці вітрини', $html);
        foreach (['Доставка · Українська', 'Доставка · Русский', 'Доставка · Deutsch', 'Оплата · Українська', 'Оплата · Русский', 'Оплата · English'] as $label) {
            $this->assertStringContainsString($label, $html, $label);
        }

        Livewire::test(ShopSettings::class)->assertFormSet([
            'terms_delivery_uk' => 'Доставка Новою Поштою', 'terms_delivery_ru' => 'Доставка Новой Почтой',
            'terms_payment_uk' => 'Оплата тільки за дні прокату', 'terms_payment_ru' => 'Оплата только за дни проката',
        ]);
    }

    public function test_the_owner_changes_a_line_and_the_header_and_the_journal_follow(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)
            ->fillForm(['terms_delivery_uk' => 'Доставка Новою Поштою або кур’єром'])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(['Доставка Новою Поштою або кур’єром', 'Оплата тільки за дні прокату'], $this->header('/favourites/'));
        $this->assertSame(['Доставка Новой Почтой', 'Оплата только за дни проката'], $this->header('/ru/favourites/'), 'the Russian line did not move');

        $notes = RentalShopSettingEvent::query()->pluck('note', 'field');
        $this->assertSame(['terms_delivery_uk'], $notes->keys()->all(), 'one line of the journal, for the one line changed');
        $this->assertSame('Доставка · Українська: «Доставка Новою Поштою» → «Доставка Новою Поштою або кур’єром»', $notes['terms_delivery_uk']);
    }

    public function test_emptying_a_line_removes_it_from_the_header_and_emptying_all_of_a_language_leaves_its_header_empty(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)
            ->fillForm(['terms_delivery_ru' => '  ', 'terms_payment_ru' => null])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame([], $this->header('/ru/favourites/'), 'nothing typed in Russian, nothing said - and not the Ukrainian instead');
        $this->assertCount(2, $this->header('/favourites/'));
        $this->assertSame('Туристический прокат Mandrivnyk', RentalShopSetting::current()->nameIn('ru'), 'the name in the same row survived');
        $this->assertSame(1, DB::table('rental_shop_setting_translations')->where('locale', 'ru')->count());

        // The Ukrainian row has no name; empty its two lines and the row has nothing left to hold.
        Livewire::test(ShopSettings::class)
            ->fillForm(['terms_delivery_uk' => '', 'terms_payment_uk' => ''])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(0, DB::table('rental_shop_setting_translations')->where('locale', 'uk')->count());
        $this->assertNull(RentalShopSetting::current()->nameIn('uk'));
        $this->assertSame([], $this->header('/favourites/'));
    }

    public function test_typing_the_name_into_a_row_that_only_holds_terms_and_clearing_it_again_leaves_the_terms(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)->fillForm(['name_uk' => 'Назва'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Назва', RentalShopSetting::current()->nameIn('uk'));
        $this->assertSame('Доставка Новою Поштою', RentalShopSetting::current()->termIn('uk', 'terms_delivery'));

        Livewire::test(ShopSettings::class)->fillForm(['name_uk' => ''])->call('save')->assertHasNoFormErrors();
        $this->assertNull(RentalShopSetting::current()->nameIn('uk'));
        $this->assertSame('Доставка Новою Поштою', RentalShopSetting::current()->termIn('uk', 'terms_delivery'), 'clearing the name must not take the terms with it');

        // Not through the screen, whose save writes the four lines again and would put them back: the model on its own.
        RentalShopSetting::fetch()->setNameIn('uk', 'Ще назва');
        RentalShopSetting::fetch()->setNameIn('uk', '');
        $this->assertSame('Доставка Новою Поштою', RentalShopSetting::fetch()->termIn('uk', 'terms_delivery'), 'setNameIn(blank) takes only the name');
    }

    public function test_a_line_longer_than_the_column_is_refused_by_the_screen_not_by_the_database(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ShopSettings::class)
            ->fillForm(['terms_payment_uk' => str_repeat('я', 256)])
            ->call('save')->assertHasFormErrors(['terms_payment_uk']);
    }
}
