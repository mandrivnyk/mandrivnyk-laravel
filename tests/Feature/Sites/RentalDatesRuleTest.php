<?php

namespace Tests\Feature\Sites;

use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Calendar\DateRefused;
use App\Modules\Rental\Calendar\DateRules;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\WeekendMode;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\RentalDates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-454: the shop gives out and takes back Monday to Friday, and a weekend is taken Friday to Monday. Legacy's
 * `shopProkatDatePolicy::normalize()`, held at the two addresses that receive dates (the calculator's and the cart's add),
 * by real HTTP requests - the server is the guard, the page only shows what it said.
 *
 * The weekday of every date is part of the case, and "today" is pinned: 2031-03-03 is a MONDAY. Around it
 * (2031): 03-07 Fri, 03-08 Sat, 03-09 Sun, 03-10 Mon, 03-14 Fri, 03-15 Sat, 03-16 Sun, 03-17 Mon.
 * Tier prices of the tariff: day 1 = 100, day 2 = 200 (the weekend rate, `price_2`), day 3 = 291, day 4 = 388.
 */
class RentalDatesRuleTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2031-03-03 12:00:00');
        Location::create(['code' => 'rd', 'name' => 'Rd', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);

        foreach (['rd-tent' => null, 'rd-plain' => WeekendMode::Disabled] as $slug => $mode) {
            $product = $this->product($slug);
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 14, 'weekend_mode' => $mode]);
            for ($day = 1; $day <= 14; $day++) {
                $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day - ($day > 2 ? $day * 3 : 0)]);
            }
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
        }
    }

    /** @return array<string, mixed> */
    private function ask(string $from, string $to, string $prefix = '', string $slug = 'rd-tent'): array
    {
        return $this->postJson($this->at($prefix.'/product/'.$slug.'/calculate/'), ['from' => $from, 'to' => $to, 'quantity' => 1])->assertOk()->json();
    }

    /** @return array<string, array{string, string, string, string, int, bool, string}> sent, sent, priced, priced, billed days, weekend, reason */
    public static function theCases(): array
    {
        return [
            'Saturday to Sunday is the forbidden one-day weekend: moved to Friday - Monday' => ['2031-03-15', '2031-03-16', '2031-03-14', '2031-03-17', 2, true, 'weekend_minimum'],
            'Friday to Saturday, the same' => ['2031-03-14', '2031-03-15', '2031-03-14', '2031-03-17', 2, true, 'weekend_minimum'],
            'Sunday to Monday, the same' => ['2031-03-16', '2031-03-17', '2031-03-14', '2031-03-17', 2, true, 'weekend_minimum'],
            'a Sunday alone, the same' => ['2031-03-16', '2031-03-16', '2031-03-14', '2031-03-17', 2, true, 'weekend_minimum'],
            'a Saturday pickup of several days: to the Monday, same length' => ['2031-03-15', '2031-03-19', '2031-03-17', '2031-03-21', 4, false, 'schedule'],
            'a Tuesday to Saturday: the return waits for the Monday' => ['2031-03-04', '2031-03-08', '2031-03-04', '2031-03-10', 6, false, 'schedule'],
            'a Thursday to Sunday: the return waits for the Monday' => ['2031-03-06', '2031-03-09', '2031-03-06', '2031-03-10', 4, false, 'schedule'],
        ];
    }

    #[DataProvider('theCases')]
    public function test_a_period_the_shop_does_not_take_is_moved_and_priced_as_the_moved_period(string $from, string $to, string $pricedFrom, string $pricedTo, int $days, bool $weekend, string $reason): void
    {
        $plain = $this->ask($pricedFrom, $pricedTo);
        $this->assertFalse(isset($plain['corrected']), 'the moved period is itself a period the shop takes: nothing more to say');

        foreach (['' => 'uk', '/ru' => 'ru'] as $prefix => $locale) {
            $answer = $this->ask($from, $to, $prefix);

            $this->assertTrue($answer['corrected']);
            $this->assertSame([$pricedFrom, $pricedTo, $reason], [$answer['from'], $answer['to'], $answer['reason']]);
            $this->assertSame([$days, $weekend], [$answer['days'], $answer['weekend']]);
            $this->assertSame($plain['total'], $answer['total'], 'the number is the price of the moved period');
            $this->assertSame($plain['unit_price'], $answer['unit_price']);

            $page = $this->get($this->at($prefix.'/product/rd-tent/'))->assertOk()->getContent();
            $key = $reason === 'weekend_minimum' ? 'data-text-weekend-moved' : 'data-text-schedule';
            $sentence = __($reason === 'weekend_minimum' ? 'sites.calculator.weekend_corrected' : 'sites.calculator.schedule_corrected', [], $locale);
            $this->assertStringContainsString($key.'="'.$sentence.'"', $page, 'the sentence that goes with the reason travels in the page, in its language');
        }
    }

    public function test_the_weekend_asked_as_a_friday_to_monday_is_two_days_at_the_price_of_day_two_and_not_four(): void
    {
        $weekend = $this->ask('2031-03-14', '2031-03-17');
        $this->assertFalse(isset($weekend['corrected']), 'the weekend offer itself is not moved');
        $this->assertSame([2, true, 200], [$weekend['days'], $weekend['weekend'], $weekend['unit_price']], 'price_2, though the calendar says four days (Fri, Sat, Sun, Mon)');

        // The Saturday that was asked for lands on the same number, with the sentence.
        $moved = $this->ask('2031-03-15', '2031-03-16');
        $this->assertSame([2, true, 200], [$moved['days'], $moved['weekend'], $moved['unit_price']]);
        $this->assertSame(200, $moved['total']);
    }

    public function test_periods_the_shop_takes_are_left_exactly_as_they_were(): void
    {
        foreach ([['2031-03-04', '2031-03-07', 3], ['2031-03-10', '2031-03-14', 4], ['2031-03-10', '2031-03-10', 1]] as [$from, $to, $days]) {
            $answer = $this->ask($from, $to);
            $this->assertSame(['days', 'days_text', 'deposit', 'deposit_part', 'deposit_text', 'total', 'unit_price', 'weekend'], collect($answer)->keys()->sort()->values()->all(), "{$from} - {$to}: nothing changed, nothing added");
            $this->assertSame($days, $answer['days']);
        }
    }

    public function test_a_tariff_with_the_weekend_switched_off_gets_no_weekend_minimum_only_the_open_days(): void
    {
        // Saturday to Sunday on a product whose own `weekend_mode` is disabled: no promo, so no Friday - Monday; the days are still shut.
        $answer = $this->ask('2031-03-15', '2031-03-16', '', 'rd-plain');
        $this->assertSame(['2031-03-17', '2031-03-18', 'schedule', 1, false], [$answer['from'], $answer['to'], $answer['reason'], $answer['days'], $answer['weekend']]);
    }

    public function test_on_a_saturday_the_friday_is_behind_us_so_the_period_goes_to_the_monday_and_keeps_its_length(): void
    {
        $this->travelTo('2031-03-08 12:00:00'); // a Saturday
        $answer = $this->ask('2031-03-08', '2031-03-09');

        $this->assertSame(['2031-03-10', '2031-03-11', 'schedule', 1], [$answer['from'], $answer['to'], $answer['reason'], $answer['days']]);
    }

    public function test_the_rule_in_the_orders_the_owner_showed_a_saturday_to_a_sunday_in_the_cart(): void
    {
        $this->post($this->at('/cart/add/'), ['product' => 'rd-tent', 'from' => '2031-03-15', 'to' => '2031-03-16', 'quantity' => 1])->assertStatus(303)->assertRedirect($this->at('/cart/'));

        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('class="cart__corrected"', $cart);
        $this->assertStringContainsString(__('sites.calculator.weekend_corrected', [], 'uk'), $cart, 'the visitor is told');
        // P-493: two dates in the item's cell, not one span - and the Saturday is in neither.
        $this->assertStringContainsString('14.03.2031', $cart);
        $this->assertStringContainsString('17.03.2031', $cart);
        $this->assertStringNotContainsString('15.03', $cart, 'the Saturday is not in the cart');

        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/checkout/success/'));

        $order = Order::query()->where('channel', 'site')->latest('id')->firstOrFail();
        $booking = RentalBooking::query()->where('order_id', $order->id)->sole();
        $this->assertSame(['2031-03-14', '2031-03-17'], [$booking->date_from->toDateString(), $booking->date_to->toDateString()], 'the booking is Friday to Monday');
    }

    public function test_a_request_that_skipped_the_page_cannot_put_a_closed_day_into_the_cart(): void
    {
        // No page, no script: a bare POST, as a bot or a hand-made form would send it.
        foreach ([['2031-03-15', '2031-03-19'], ['2031-03-04', '2031-03-08'], ['2031-03-09', '2031-03-09']] as [$from, $to]) {
            $this->post($this->at('/cart/add/'), ['product' => 'rd-tent', 'from' => $from, 'to' => $to, 'quantity' => 1])->assertStatus(303);
        }

        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        foreach (['08.03', '09.03', '15.03', '16.03'] as $closedDay) {
            $this->assertStringNotContainsString($closedDay, $cart, "{$closedDay} is a Saturday or a Sunday");
        }
        $this->assertSame(3, substr_count($cart, 'class="cart__line"') ?: substr_count($cart, 'cart__line'), 'the three lines are there, moved');
    }

    public function test_with_auto_correct_off_the_calculator_refuses_and_says_why_in_the_visitors_language(): void
    {
        config(['shop.auto_correct_dates' => false]);

        $cases = [
            ['2031-03-15', '2031-03-16', 'weekend_rejected'],
            ['2031-03-14', '2031-03-15', 'weekend_rejected'],
            ['2031-03-15', '2031-03-19', 'schedule_rejected'],
            ['2031-03-04', '2031-03-08', 'schedule_rejected'],
            ['2031-02-24', '2031-02-26', 'past_rejected'],
        ];
        foreach (['' => 'uk', '/ru' => 'ru'] as $prefix => $locale) {
            foreach ($cases as [$from, $to, $reason]) {
                $response = $this->postJson($this->at($prefix.'/product/rd-tent/calculate/'), ['from' => $from, 'to' => $to, 'quantity' => 1])->assertStatus(422);
                $this->assertSame($reason, $response->json('reason'), "{$from} - {$to}");
                $this->assertSame(__('sites.calculator.'.$reason, [], $locale), $response->json('message'));
                $this->assertArrayNotHasKey('total', $response->json(), 'no price for dates that were refused');
            }
        }

        // What the shop takes is still priced.
        $this->postJson($this->at('/product/rd-tent/calculate/'), ['from' => '2031-03-14', 'to' => '2031-03-17', 'quantity' => 1])->assertOk()->assertJsonPath('days', 2);
        $this->postJson($this->at('/product/rd-tent/calculate/'), ['from' => '2031-03-04', 'to' => '2031-03-07', 'quantity' => 1])->assertOk()->assertJsonPath('days', 3);
    }

    public function test_with_auto_correct_off_the_cart_takes_nothing_and_says_why(): void
    {
        config(['shop.auto_correct_dates' => false]);

        $this->post($this->at('/cart/add/'), ['product' => 'rd-tent', 'from' => '2031-03-15', 'to' => '2031-03-16', 'quantity' => 1])->assertStatus(303)->assertRedirect($this->at('/cart/'));

        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('class="cart__invalid"', $cart);
        $this->assertStringContainsString(__('sites.calculator.weekend_rejected', [], 'uk'), $cart);
        $this->assertStringContainsString('cart__empty', $cart, 'nothing was added');
        $this->assertStringNotContainsString('class="cart__corrected"', $cart, 'refused is not moved');
    }

    public function test_the_rule_unit_refuses_with_the_reason_and_the_default_is_the_productions_one(): void
    {
        $this->assertTrue(DateRules::AUTO_CORRECT);
        $this->assertTrue(DateRules::autoCorrect());
        $this->assertSame([1, 2, 3, 4, 5], DateRules::WORKING_DAYS, 'production, measured 2026-10-24');

        try {
            RentalDates::normalize('2031-03-15', '2031-03-16', true, false);
            $this->fail('a Saturday was taken');
        } catch (DateRefused $refused) {
            $this->assertSame('weekend_rejected', $refused->reason);
        }
        // With the weekend promo off for the tariff, the refusal is about the schedule, not the weekend.
        $this->expectExceptionObject(new DateRefused('schedule_rejected'));
        RentalDates::normalize('2031-03-15', '2031-03-16', false, false);
    }
}
