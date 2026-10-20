<?php

namespace Tests\Feature\Rental;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalSetting;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Pricing\RentalQuote;
use App\Modules\Rental\Pricing\TariffFactory;
use App\Modules\Rental\Pricing\WeekendRule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-392: the weekend rule is `WeekendRule`, and a row in `rental_settings` changes nothing. The
 * row written here disagrees with the rule on every value; the quote and the factory must not notice.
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

    public function test_a_row_in_the_table_changes_neither_the_settings_nor_the_quote(): void
    {
        $product = $this->makeProduct();
        $before = RentalQuote::for($product->fresh(), $this->friday(), $this->friday()->addDays(3), 1);
        $this->assertTrue($before->weekend, 'Friday to Monday is the weekend');
        $this->assertSame(2, $before->billedDays);
        $this->assertSame(150.0, $before->unitPrice);

        RentalSetting::create([
            'weekend_enabled' => false, 'weekend_pickup_weekday' => 3, 'weekend_return_weekday' => 6,
            'weekend_billed_days' => 5, 'weekend_tier_day' => 4, 'blocked_dates' => [],
        ]);

        $this->assertSame(self::SETTINGS, (new TariffFactory)->weekendSettings());
        $after = RentalQuote::for($product->fresh(), $this->friday(), $this->friday()->addDays(3), 1);
        $this->assertEquals($before, $after);
    }
}
