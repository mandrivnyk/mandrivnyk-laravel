<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalSetting;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Pricing\RentalQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-340: the rental calculator of the product page. Every request is a real HTTP request: the
 * route, the middleware and the answer's shape are part of what is checked. That the answer says
 * nothing about the park is the business of `AvailabilityStaysBehindTheBackendTest`.
 */
class CalculatorTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** Three products with three different tariffs: day 1..14 and the rate of every day after. */
    private const TARIFFS = [
        'calc-tent' => ['next' => 90, 'deposit' => '12182', 'step' => 100],
        'calc-bag' => ['next' => 35, 'deposit' => '4000', 'step' => 40],
        'calc-stove' => ['next' => 20, 'deposit' => '1500', 'step' => 25],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TARIFFS as $slug => $t) {
            $product = $this->product($slug);
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => $t['next'], 'tier_count' => 14]);
            for ($day = 1; $day <= 14; $day++) {
                // Not a straight line, so that a wrong day cannot hit the right price by luck.
                $tariff->tiers()->create(['day' => $day, 'price' => $t['step'] * $day - ($day > 2 ? $day * 3 : 0)]);
            }
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $t['deposit'], 'is_available' => true, 'sort' => 0]);
            // A cheaper used variant: since P-464 the deposit IS its price (legacy: used price, else the product's).
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => (string) ((int) $t['deposit'] - 1000), 'is_available' => true, 'sort' => 1]);
        }
    }

    /** @return array<string, mixed> */
    private function ask(string $slug, string $from, string $to, int|string $quantity = 1, string $prefix = ''): array
    {
        $response = $this->postJson($this->at($prefix.'/product/'.$slug.'/calculate/'), ['from' => $from, 'to' => $to, 'quantity' => $quantity])->assertOk();

        return $response->json();
    }

    /** @return array<int, int> day => price printed in the page's own price table, plus 'next' */
    private function tableOf(string $slug): array
    {
        $html = $this->get($this->at('/product/'.$slug.'/'))->assertOk()->getContent();
        preg_match('~<section class="tariff">.*?</section>~s', $html, $section);
        preg_match_all('~<th scope="row">(.*?)</th>\s*<td>(.*?)</td>~s', $section[0], $rows, PREG_SET_ORDER);

        $table = [];
        foreach ($rows as $i => $row) {
            $table[$i + 1] = (int) preg_replace('/\D/', '', $row[2]);
        }

        return $table;
    }

    private function depositOnThePage(string $slug): int
    {
        $html = $this->get($this->at('/product/'.$slug.'/'))->assertOk()->getContent();
        preg_match('~<p class="deposit[^"]*">.*?<span class="deposit__sum"[^>]*>([\d\s\x{00a0}]+)~su', $html, $m);

        return (int) preg_replace('/\D/', '', $m[1]);
    }

    public function test_the_price_is_the_one_in_the_page_table_for_one_seven_and_fourteen_days_on_three_products(): void
    {
        $checked = 0;
        foreach (array_keys(self::TARIFFS) as $slug) {
            $table = $this->tableOf($slug);
            $this->assertCount(15, $table, 'fourteen days and the next day');

            foreach ([1, 7, 14] as $days) {
                // Tuesday to Tuesday-plus-N: never a weekend offer.
                $answer = $this->ask($slug, '2031-03-04', date('Y-m-d', strtotime('2031-03-04 +'.$days.' days')));
                $this->assertSame($days, $answer['days']);
                $this->assertFalse($answer['weekend']);
                $this->assertSame($table[$days], $answer['unit_price'], "{$slug}, {$days} days");
                $this->assertSame($table[$days], $answer['total']);
                $checked++;
            }
        }
        $this->assertSame(9, $checked);
    }

    public function test_past_fourteen_days_it_is_the_last_step_plus_the_next_day_rate_for_every_extra_day(): void
    {
        foreach (self::TARIFFS as $slug => $t) {
            $table = $this->tableOf($slug);
            $answer = $this->ask($slug, '2031-03-04', '2031-03-24');

            $this->assertSame(20, $answer['days']);
            $this->assertSame($table[14] + 6 * $t['next'], $answer['unit_price'], "{$slug}: price_14 + 6 x price_next");
            $this->assertSame($table[15], $t['next'], 'the table prints the same next-day rate');
        }
        $tent = $this->ask('calc-tent', '2031-03-04', '2031-03-24');
        $this->assertSame(1400 - 14 * 3 + 6 * 90, $tent['unit_price']);
    }

    public function test_the_total_is_the_unit_price_times_the_quantity_and_the_quantity_has_no_ceiling(): void
    {
        $one = $this->ask('calc-bag', '2031-03-04', '2031-03-07');
        $many = $this->ask('calc-bag', '2031-03-04', '2031-03-07', 5000);

        $this->assertSame($one['unit_price'], $many['unit_price']);
        $this->assertSame($one['unit_price'] * 5000, $many['total']);
    }

    public function test_friday_to_monday_is_a_weekend_and_costs_the_price_of_day_two(): void
    {
        $this->assertSame(5, (int) date('w', strtotime('2031-03-07')), 'a Friday');
        $this->assertSame(1, (int) date('w', strtotime('2031-03-10')), 'a Monday');

        foreach (array_keys(self::TARIFFS) as $slug) {
            $table = $this->tableOf($slug);
            $answer = $this->ask($slug, '2031-03-07', '2031-03-10');

            $this->assertTrue($answer['weekend']);
            $this->assertSame(2, $answer['days']);
            $this->assertSame($table[2], $answer['unit_price'], "{$slug}: price_2, not three days' price ({$table[3]})");
        }

        // Friday to Tuesday is no weekend offer: the span differs, so it is billed by its days.
        $longer = $this->ask('calc-tent', '2031-03-07', '2031-03-11');
        $this->assertFalse($longer['weekend']);
        $this->assertSame(4, $longer['days']);
    }

    public function test_the_deposit_is_the_number_the_page_prints_on_three_products(): void
    {
        foreach (self::TARIFFS as $slug => $t) {
            $this->assertSame((int) $t['deposit'] - 1000, $this->depositOnThePage($slug), 'P-464: the used variant, not the new one');
            $this->assertSame($this->depositOnThePage($slug), $this->ask($slug, '2031-03-04', '2031-03-05')['deposit']);
        }
    }

    /**
     * P-389 added a sixth key, `offer`, and this test still says FIVE on purpose: this fixture
     * sits BELOW the threshold, so the offer does not show. The two numbers that make that true
     * are asserted here rather than written in a comment, so they are measured by the run and
     * not by memory - and when someone moves the fixture past the threshold, this goes red and
     * the new key has to be declared instead of appearing quietly.
     */
    public function test_the_answer_has_exactly_five_fields_in_both_languages(): void
    {
        $used = (int) self::TARIFFS['calc-tent']['deposit'] - 1000;

        foreach (['', '/ru'] as $prefix) {
            $answer = $this->ask('calc-tent', '2031-03-04', '2031-03-07', 2, $prefix);
            $keys = array_keys($answer);
            sort($keys);

            $this->assertLessThan($used * 2 * 70, $answer['total'] * 100, 'the rental stays below 70 % of the used price x quantity, so there is no offer');
            $this->assertSame(['days', 'days_text', 'deposit', 'deposit_part', 'deposit_text', 'total', 'unit_price', 'weekend'], $keys, 'no correction and no purchase offer: exactly these eight (P-492 deposit_text, P-508 days_text: the words belong on the server)');
        }
    }

    /**
     * P-387: the storefront moves a period that begins in the past to start today, so "price it
     * where it lies" is no longer reachable through this address at all. The only place left for
     * the old behaviour is a direct {@see RentalQuote::for()},
     * which prices what it is given and which the storefront never calls with a past date.
     *
     * The day is pinned on purpose. The LENGTH survives the move, but the BILLED days need not:
     * a moved period running Friday -> Monday is the weekend, and the weekend rule bills it as
     * two days. Taking "today" from the clock made this test green six days a week and red on
     * Fridays - measured on every weekday while P-387 was being merged.
     */
    public function test_a_period_that_begins_in_the_past_is_moved_to_today_before_it_is_priced(): void
    {
        $this->travelTo('2026-10-23 12:00:00');
        $friday = $this->ask('calc-bag', '2001-03-05', '2001-03-08');

        $this->assertTrue($friday['corrected'], 'the answer says it moved the period');
        $this->assertSame(['2026-10-23', '2026-10-26'], [$friday['from'], $friday['to']], 'three days, starting today');
        $this->assertTrue($friday['weekend'], 'Friday to Monday is the weekend');
        $this->assertSame(2, $friday['days'], 'the weekend is billed as two days, not three');
        $this->assertGreaterThan(0, $friday['total']);

        // P-454: this was Wednesday 2026-10-21 -> Saturday 10-24. The shop does not take things back on a Saturday, so the
        // return would now be moved to the Monday (WorkingDaysTest holds that); a Monday start keeps the point of this case.
        $this->travelTo('2026-10-19 12:00:00');
        $wednesday = $this->ask('calc-bag', '2001-03-05', '2001-03-08');

        $this->assertTrue($wednesday['corrected'], 'the answer says it moved the period');
        $this->assertSame(['2026-10-19', '2026-10-22'], [$wednesday['from'], $wednesday['to']], 'the same three days, moved');
        $this->assertFalse($wednesday['weekend'], 'Monday to Thursday is not the weekend');
        $this->assertSame(3, $wednesday['days'], 'and then all three are billed');
        $this->assertGreaterThan(0, $wednesday['total']);
    }

    public function test_a_request_that_is_not_a_request_is_refused_with_a_message_and_nothing_else(): void
    {
        foreach ([
            ['from' => '2031-03-10', 'to' => '2031-03-04', 'quantity' => 1],
            ['from' => 'x', 'to' => '2031-03-04', 'quantity' => 1],
            ['from' => '2031-03-04', 'to' => '2031-03-06', 'quantity' => 0],
            ['from' => '2031-03-04', 'to' => '2031-03-06'],
        ] as $payload) {
            $response = $this->postJson($this->at('/product/calc-tent/calculate/'), $payload)->assertStatus(422);
            $this->assertSame(['message'], array_keys($response->json()));
        }
        $this->postJson($this->at('/product/no-such-product/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-06', 'quantity' => 1])->assertNotFound();
    }

    public function test_an_unpublished_product_is_not_priced(): void
    {
        $this->product('calc-hidden', published: false);

        $this->postJson($this->at('/product/calc-hidden/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-06', 'quantity' => 1])->assertNotFound();
    }

    public function test_the_page_carries_the_calculator_with_its_address_and_the_fields(): void
    {
        $html = $this->get($this->at('/ru/product/calc-tent/'))->assertOk()->getContent();

        $this->assertStringContainsString('data-calculator', $html);
        $this->assertStringContainsString('data-url="/ru/product/calc-tent/calculate/"', $html);
        $this->assertStringContainsString('name="from"', $html);
        $this->assertStringContainsString('name="to"', $html);
        $this->assertStringContainsString('name="quantity"', $html);
        $this->assertStringContainsString('/js/calculator.js', $html);
        $this->assertFileExists(public_path('js/calculator.js'));
    }

    public function test_the_calendar_knows_the_shops_closed_dates_and_not_the_product(): void
    {
        RentalSetting::create([
            'blocked_dates' => ['2031-05-01', '02.05.2031', 'not a date', '2031-05-01'],
        ]);

        $sets = [];
        foreach (array_keys(self::TARIFFS) as $slug) {
            foreach (['', '/ru'] as $prefix) {
                $html = $this->get($this->at($prefix.'/product/'.$slug.'/'))->assertOk()->getContent();
                preg_match('~data-closed-dates="([^"]*)"~', $html, $m);
                $sets[] = json_decode(html_entity_decode($m[1]), true);
            }
        }

        $this->assertCount(6, $sets);
        $this->assertSame([['2031-05-01', '2031-05-02']], array_values(array_unique($sets, SORT_REGULAR)), 'the same two dates on every page');
        $this->assertSame(2, count($sets[0]));
    }

    public function test_without_settings_the_calendar_closes_nothing(): void
    {
        $html = $this->get($this->at('/product/calc-tent/'))->assertOk()->getContent();

        $this->assertStringContainsString('data-closed-dates="[]"', $html);
        $this->assertStringNotContainsString('calculator__closed', $html);
    }

    public function test_a_product_with_no_tariff_prices_at_zero_and_does_not_fall_over(): void
    {
        $this->product('calc-no-tariff');

        $this->postJson($this->at('/product/calc-no-tariff/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-06', 'quantity' => 1])
            ->assertOk()->assertJson(['total' => 0, 'unit_price' => 0, 'deposit' => null]);
    }
}
