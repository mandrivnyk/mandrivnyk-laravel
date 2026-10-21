<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\RentalSetting;
use App\Modules\Rental\Models\RentalShopSettingEvent;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Settings\ClosedDates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-404: the closed days of the shop have a place to be written. What is typed on the screen reaches the
 * product page (a real HTTP request), what is taken off returns the page as it was, every change is a
 * line of the journal, and an empty list is a legal state.
 */
class ClosedDatesScreenTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->fullAccess()->create());
        $product = $this->product('closed-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 2]);
        $tariff->tiers()->create(['day' => 1, 'price' => 100]);
        $tariff->tiers()->create(['day' => 2, 'price' => 180]);
    }

    private function save(array $dates): void
    {
        Livewire::test(ShopSettings::class)->fillForm(['blocked_dates' => $dates])->call('save')->assertHasNoFormErrors();
    }

    /** @return list<string> what the product page hands to the calendar */
    private function onThePage(): array
    {
        $html = $this->get($this->at('/product/closed-tent/'))->assertOk()->getContent();
        preg_match('~data-closed-dates="([^"]*)"~', $html, $m);

        return json_decode(html_entity_decode($m[1]), true);
    }

    /** @return list<string> */
    private function notes(): array
    {
        return RentalShopSettingEvent::query()->orderBy('id')->pluck('note')->all();
    }

    public function test_a_day_added_on_the_screen_changes_the_product_page_and_taking_it_off_brings_the_page_back(): void
    {
        $before = $this->get($this->at('/product/closed-tent/'))->assertOk()->getContent();
        $this->assertSame([], $this->onThePage());

        $this->save(['25.12.2031', '2031-05-01', '25.12.2031']);

        $this->assertSame(['2031-05-01', '2031-12-25'], $this->onThePage(), 'sorted, no repeat, any of the three writings');
        $this->assertStringContainsString('01.05.2031, 25.12.2031', $this->get($this->at('/product/closed-tent/'))->getContent());
        $this->assertSame(['2031-05-01', '2031-12-25'], RentalSetting::query()->first()->blocked_dates);

        $this->save([]);

        $this->assertSame([], $this->onThePage());
        $this->assertSame($before, $this->get($this->at('/product/closed-tent/'))->getContent(), 'the page is as it was');
    }

    public function test_the_change_is_a_line_of_the_journal_in_dates_and_words(): void
    {
        $this->save(['25.12.2031']);
        $this->save(['25.12.2031', '01.05.2031']);
        $this->save([]);

        $this->assertSame([
            'Закриті дні: закритих днів немає → «25.12.2031»',
            'Закриті дні: «25.12.2031» → «01.05.2031», «25.12.2031»',
            'Закриті дні: «01.05.2031», «25.12.2031» → закритих днів немає',
        ], $this->notes());
        $this->assertSame('blocked_dates', RentalShopSettingEvent::first()->field);
    }

    public function test_an_untouched_save_writes_neither_a_line_nor_a_row_and_an_empty_list_is_no_failure(): void
    {
        $this->assertSame(0, RentalSetting::query()->count());

        Livewire::test(ShopSettings::class)->assertSet('data.blocked_dates', [])->call('save')->assertHasNoFormErrors();

        $this->assertSame([], $this->notes());
        $this->assertSame(0, RentalSetting::query()->count(), 'nothing to say, no row');
        $this->assertSame([], ClosedDates::all());
        $this->assertSame([], $this->onThePage());
    }

    public function test_a_past_day_stays_until_it_is_taken_off_by_hand(): void
    {
        $this->save(['01.01.2001', '25.12.2031']);
        $this->save(['01.01.2001', '25.12.2031', '01.05.2031']);

        $this->assertSame(['2001-01-01', '2031-05-01', '2031-12-25'], ClosedDates::all());
        Livewire::test(ShopSettings::class)->assertSet('data.blocked_dates', ['01.01.2001', '01.05.2031', '25.12.2031']);
    }

    public function test_a_word_that_is_not_a_day_is_refused_and_nothing_is_written(): void
    {
        foreach (['завтра', '31.02.2031', '2031/05/01'] as $bad) {
            Livewire::test(ShopSettings::class)->fillForm(['blocked_dates' => [$bad]])->call('save')->assertHasFormErrors(['blocked_dates.0']);
        }

        $this->assertSame(0, RentalSetting::query()->count());
        $this->assertSame([], $this->notes());
    }

    public function test_the_tab_is_on_the_page_over_http(): void
    {
        $this->get(ShopSettings::getUrl())->assertOk()->assertSee('Закриті дні')->assertSee('data.blocked_dates', false);
    }
}
