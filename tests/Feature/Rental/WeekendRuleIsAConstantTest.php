<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalSetting;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Pricing\RentalQuote;
use App\Modules\Rental\Pricing\Tariff;
use App\Modules\Rental\Pricing\TariffFactory;
use App\Modules\Rental\Pricing\WeekendRule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-392: the weekend rule is `WeekendRule` and nothing else.
 *
 * This test used to say "a row in `rental_settings` changes neither the settings nor the quote",
 * and it proved that by writing a row whose five values all disagreed with the rule. After the
 * owner's decision of 2026-10-20 that assertion is IMPOSSIBLE TO MAKE: the five `weekend_*`
 * columns are gone, so there is nowhere to write the disagreement. Do not go looking for the
 * missing test - the stronger statement took its place: the mistake can no longer be expressed.
 *
 * What guards the rule now is here and in one grep: zero mentions of `rental_settings` in
 * `TariffFactory`.
 */
class WeekendRuleIsAConstantTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const SETTINGS = ['enabled' => true, 'pickup_weekday' => 5, 'return_weekday' => 1, 'billed_days' => 2, 'tier_day' => 2];

    private function makeProduct(): CatalogueProduct
    {
        $product = $this->product('p392-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 50, 'tier_count' => 5]);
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

    public function test_the_five_values_are_the_production_ones(): void
    {
        $this->assertSame(self::SETTINGS, (new TariffFactory)->weekendSettings());
        $this->assertSame(5, WeekendRule::PICKUP_WEEKDAY);
    }

    /**
     * The one source, read from the other end: `Tariff`'s own constructor defaults.
     *
     * Comparing the VALUES would prove nothing here - a literal `2` equals `WeekendRule::TIER_DAY`
     * today, so such a test stays green with two sources and only looks like a guard. Reflection
     * is asked for the NAME of the default instead, which is the thing the card is about: one
     * source, not two. The values are checked as well, because a wrong constant would still be a
     * constant.
     */
    public function test_the_defaults_of_the_tariff_name_the_rule_instead_of_repeating_its_numbers(): void
    {
        $expected = [
            'weekendEnabled' => 'App\Modules\Rental\Pricing\WeekendRule::ENABLED',
            'weekendTierDay' => 'App\Modules\Rental\Pricing\WeekendRule::TIER_DAY',
            'weekendBilledDays' => 'App\Modules\Rental\Pricing\WeekendRule::BILLED_DAYS',
        ];

        $named = [];
        foreach ((new \ReflectionMethod(Tariff::class, '__construct'))->getParameters() as $parameter) {
            if (! array_key_exists($parameter->getName(), $expected)) {
                continue;
            }
            $this->assertTrue($parameter->isDefaultValueConstant(), $parameter->getName().' defaults to a literal, so the rule has a second home');
            $named[$parameter->getName()] = $parameter->getDefaultValueConstantName();
        }

        $this->assertSame($expected, $named);

        $bare = new Tariff([], tierCount: 0);
        $this->assertSame([WeekendRule::ENABLED, WeekendRule::TIER_DAY, WeekendRule::BILLED_DAYS],
            [$bare->isWeekendEnabled(), $bare->weekendTierDay(), $bare->weekendBilledDays()]);
    }

    /**
     * P-393 changed this test: it used to say `weekend_enabled` was gone from `rental_settings` and the model
     * took `['blocked_dates']` alone. The first still holds (the column came back in `rental_shop_settings`, where
     * the screen writes it); the second holds too. The FOUR other columns stay gone, and that is what it guards.
     */
    public function test_the_table_has_nowhere_left_to_disagree_with_the_rule(): void
    {
        foreach (['weekend_enabled', 'weekend_pickup_weekday', 'weekend_return_weekday', 'weekend_billed_days', 'weekend_tier_day'] as $column) {
            $this->assertFalse(Schema::hasColumn('rental_settings', $column), $column.' is not in the price rules table');
        }
        foreach (['weekend_pickup_weekday', 'weekend_return_weekday', 'weekend_billed_days', 'weekend_tier_day'] as $column) {
            $this->assertFalse(Schema::hasColumn('rental_shop_settings', $column), $column.' is a constant, so no row can set it');
        }
        $this->assertTrue(Schema::hasColumn('rental_settings', 'blocked_dates'), 'closed days are data and stay');
        $this->assertSame(['blocked_dates'], (new RentalSetting)->getFillable(), 'and the model accepts nothing else');
    }

    public function test_a_row_in_the_table_still_leaves_the_quote_priced_by_the_rule(): void
    {
        $product = $this->makeProduct();
        $before = RentalQuote::for($product->fresh(), $this->friday(), $this->friday()->addDays(3), 1);
        $this->assertTrue($before->weekend, 'Friday to Monday is the weekend');
        $this->assertSame(2, $before->billedDays);
        $this->assertSame(150.0, $before->unitPrice);

        RentalSetting::create(['blocked_dates' => []]);

        $this->assertSame(self::SETTINGS, (new TariffFactory)->weekendSettings());
        $after = RentalQuote::for($product->fresh(), $this->friday(), $this->friday()->addDays(3), 1);
        $this->assertEquals($before, $after);
    }
}
