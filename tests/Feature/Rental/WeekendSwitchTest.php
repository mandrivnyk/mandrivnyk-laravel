<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Enums\WeekendMode;
use App\Modules\Rental\Filament\Pages\ShopSettings;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CurrentShopSetting;
use App\Modules\Rental\Models\RentalSetting;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalShopSettingEvent;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Pricing\RentalQuote;
use App\Modules\Rental\Pricing\TariffFactory;
use App\Modules\Rental\Pricing\WeekendRule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-393: the one switch of the weekend promo for the whole shop. Friday to Monday is two paid days
 * with the promo on and three with it off; a tariff's own `weekend_mode` beats the switch both ways.
 */
class WeekendSwitchTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function makeProduct(string $slug = 'p393-tent', ?WeekendMode $mode = null): CatalogueProduct
    {
        $product = $this->product($slug);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 50, 'tier_count' => 5, 'weekend_mode' => $mode]);
        foreach ([1 => 100, 2 => 150, 3 => 300, 4 => 400, 5 => 500] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '1000', 'is_available' => true, 'sort' => 0]);

        return $product;
    }

    private function friday(): CarbonImmutable
    {
        $friday = CarbonImmutable::parse('2031-05-02');
        $this->assertSame(5, $friday->dayOfWeek);

        return $friday;
    }

    private function quote(CatalogueProduct $product): RentalQuote
    {
        return RentalQuote::for($product->fresh(), $this->friday(), $this->friday()->addDays(3), 1);
    }

    private function switchTo(bool $on): void
    {
        RentalShopSetting::current()->update(['weekend_enabled' => $on]);
    }

    public function test_switching_off_changes_the_price_friday_to_monday_two_days_become_three(): void
    {
        $product = $this->makeProduct();

        $on = $this->quote($product);
        $this->assertSame([true, 2, 150.0, 150.0], [$on->weekend, $on->billedDays, $on->unitPrice, $on->totalPrice]);

        $this->switchTo(false);

        $off = $this->quote($product);
        $this->assertSame([false, 3, 300.0, 300.0], [$off->weekend, $off->billedDays, $off->unitPrice, $off->totalPrice]);

        $this->switchTo(true);
        $this->assertEquals($on, $this->quote($product), 'and back on gives the first answer');
    }

    public function test_a_tariff_with_its_own_mode_beats_the_switch_and_a_tariff_without_follows_it(): void
    {
        $inherits = $this->makeProduct('p393-null');
        $forced = $this->makeProduct('p393-forced', WeekendMode::Enabled);
        $barred = $this->makeProduct('p393-barred', WeekendMode::Disabled);

        $this->switchTo(false);
        $this->assertSame([false, true, false], [$this->quote($inherits)->weekend, $this->quote($forced)->weekend, $this->quote($barred)->weekend], 'switch off');
        $this->assertSame(2, $this->quote($forced)->billedDays, 'the exception keeps the promo whole');

        $this->switchTo(true);
        $this->assertSame([true, true, false], [$this->quote($inherits)->weekend, $this->quote($forced)->weekend, $this->quote($barred)->weekend], 'switch on');
    }

    public function test_an_empty_table_means_the_promo_is_on_and_a_price_quote_writes_nothing(): void
    {
        $product = $this->makeProduct();
        DB::table('rental_shop_setting_translations')->delete();
        DB::table('rental_shop_settings')->delete();
        app(CurrentShopSetting::class)->forget();

        $this->assertTrue(WeekendRule::ENABLED);
        $this->assertTrue((new TariffFactory)->weekendSettings()['enabled']);
        $this->assertTrue($this->quote($product)->weekend);
        $this->assertSame(0, RentalShopSetting::count(), 'reading the switch does not create the row');
    }

    public function test_the_buyer_sees_the_switch_in_the_calculator_over_http(): void
    {
        $this->makeProduct();
        $ask = fn () => $this->postJson($this->at('/product/p393-tent/calculate/'), ['from' => '2031-05-02', 'to' => '2031-05-05', 'quantity' => 1])->assertOk()->json();

        $on = $ask();
        $this->assertSame([true, 2, 150], [$on['weekend'], $on['days'], $on['total']]);

        $this->switchTo(false);

        $off = $ask();
        $this->assertSame([false, 3, 300], [$off['weekend'], $off['days'], $off['total']]);
    }

    public function test_the_owner_turns_it_off_on_the_screen_and_the_journal_says_so(): void
    {
        $owner = User::factory()->fullAccess()->create();
        $this->actingAs($owner);

        $html = html_entity_decode($this->get(ShopSettings::getUrl())->assertOk()->getContent());
        $this->assertStringContainsString('Акція «Вікенд»', $html);
        $this->assertTrue(RentalShopSetting::current()->weekend_enabled);

        Livewire::test(ShopSettings::class)->assertFormSet(['weekend_enabled' => true])
            ->fillForm(['weekend_enabled' => false])->call('save')->assertHasNoFormErrors();

        $this->assertFalse(RentalShopSetting::fetch()->weekend_enabled);
        $this->assertFalse((new TariffFactory)->weekendSettings()['enabled']);
        $this->assertSame(['Акція «Вікенд»: увімкнено → вимкнено'], RentalShopSettingEvent::query()->orderBy('id')->pluck('note')->all());

        Livewire::test(ShopSettings::class)->call('save')->assertHasNoFormErrors();
        $this->assertCount(1, RentalShopSettingEvent::all(), 'a save that changes nothing writes nothing');
    }

    public function test_only_the_one_column_came_back_and_it_lives_where_the_screen_writes(): void
    {
        $this->assertTrue(Schema::hasColumn('rental_shop_settings', 'weekend_enabled'));
        $this->assertFalse(Schema::hasColumn('rental_settings', 'weekend_enabled'));
        foreach (['weekend_pickup_weekday', 'weekend_return_weekday', 'weekend_billed_days', 'weekend_tier_day'] as $column) {
            foreach (['rental_settings', 'rental_shop_settings'] as $table) {
                $this->assertFalse(Schema::hasColumn($table, $column), "$table.$column");
            }
        }
        $this->assertSame(['blocked_dates'], (new RentalSetting)->getFillable());
    }
}
