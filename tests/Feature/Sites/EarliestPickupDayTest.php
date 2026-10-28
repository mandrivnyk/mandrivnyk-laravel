<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\RentalDates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-455: the day the pickup field opens on is the SERVER's, printed on the calculator as `data-earliest`: today when the
 * shop gives out today, else the next open day (a Saturday opens on the Monday). The page stores nothing and the server stays
 * the judge: a period sent past the page is still moved or refused. The script's own behaviour is in tests/Browser/RememberedDatesTest.
 */
class EarliestPickupDayTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $product = $this->product('ep-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 2]);
        foreach ([1 => 100, 2 => 150] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
    }

    /** @return array<string, array{string, string}> the day now, the day the field opens on */
    public static function days(): array
    {
        return [
            'Wednesday is open' => ['2031-03-05 12:00:00', '2031-03-05'],
            'Friday is open' => ['2031-03-07 09:00:00', '2031-03-07'],
            'Saturday is closed, Monday is the first day' => ['2031-03-08 12:00:00', '2031-03-10'],
            'Sunday is closed, Monday is the first day' => ['2031-03-09 12:00:00', '2031-03-10'],
        ];
    }

    /** @dataProvider days */
    #[DataProvider('days')]
    public function test_the_page_prints_the_first_day_the_shop_gives_out(string $now, string $expected): void
    {
        $this->travelTo($now);

        $html = $this->get($this->at('/product/ep-tent/'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<section class="calculator"[^>]*data-earliest="([^"]*)"~s', $html, $m));
        $this->assertSame($expected, $m[1]);
        $this->assertSame($expected, RentalDates::earliest());
        $this->assertStringContainsString('data-working-days="[1,2,3,4,5]"', $html);
    }

    public function test_a_period_sent_past_the_page_is_still_judged_by_the_server(): void
    {
        $this->travelTo('2031-03-08 12:00:00'); // a Saturday

        // Today is closed: a pickup "today" is moved to Monday, whatever the page showed.
        $this->postJson($this->at('/product/ep-tent/calculate/'), ['from' => '2031-03-08', 'to' => '2031-03-12', 'quantity' => 1])
            ->assertOk()->assertJsonPath('corrected', true)->assertJsonPath('from', '2031-03-10');

        config(['shop.auto_correct_dates' => false]);
        $this->postJson($this->at('/product/ep-tent/calculate/'), ['from' => '2031-03-08', 'to' => '2031-03-12', 'quantity' => 1])
            ->assertStatus(422)->assertJsonPath('reason', 'schedule_rejected');
        $this->postJson($this->at('/product/ep-tent/calculate/'), ['from' => '2031-03-07', 'to' => '2031-03-12', 'quantity' => 1])
            ->assertStatus(422)->assertJsonPath('reason', 'past_rejected');
        $this->postJson($this->at('/product/ep-tent/calculate/'), ['from' => '2031-03-11', 'to' => '2031-03-17', 'quantity' => 1])
            ->assertOk();
        $this->postJson($this->at('/product/ep-tent/calculate/'), ['from' => '2031-03-15', 'to' => '2031-03-19', 'quantity' => 1])
            ->assertStatus(422)->assertJsonPath('reason', 'schedule_rejected');
    }
}
