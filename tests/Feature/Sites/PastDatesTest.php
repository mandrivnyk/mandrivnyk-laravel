<?php

namespace Tests\Feature\Sites;

use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\ShopTime;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalShopSetting;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\RentalDates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P-387: a period that begins in the past is moved to start today (production's `auto_correct_dates = 1`),
 * and the visitor is told so. Every request is a real HTTP request. "Today" is fixed: Tuesday 2031-03-04
 * (a Tuesday-to-Saturday period is never a weekend offer, so the days are the calendar days).
 *
 * The pricing itself still judges no date: `CalculatorTest` asks for a 2001 period and gets a price, and that
 * test is untouched. What is held here is the edge that receives the dates.
 */
class PastDatesTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private const UK = 'Неможливо оформити оренду на минулі дати. Ми перенесли вибраний період на найближчі доступні дати.';

    private const RU = 'Нельзя оформить аренду на прошедшие даты. Мы перенесли выбранный период на ближайшие доступные даты.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2031-03-04 12:00:00');
        Location::create(['code' => 'pd', 'name' => 'Pd', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);

        $product = $this->product('pd-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            // Not a straight line, so that a price of the wrong length cannot match by luck.
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day - ($day > 2 ? $day * 3 : 0)]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
    }

    /** P-454: PastDates became {@see RentalDates}; what these assertions hold is the same three keys. */
    private function fix(string $from, string $to): array
    {
        return \Illuminate\Support\Arr::only(RentalDates::normalize($from, $to), ['from', 'to', 'corrected']);
    }

    /** @return array<string, mixed> */
    private function ask(string $from, string $to, string $prefix = ''): array
    {
        return $this->postJson($this->at($prefix.'/product/pd-tent/calculate/'), ['from' => $from, 'to' => $to, 'quantity' => 1])->assertOk()->json();
    }

    /** @return array<string, array{string, string, string, string, int}> sent from, sent to, priced from, priced to, days */
    public static function threeCases(): array
    {
        return [
            'both dates in the past' => ['2031-02-20', '2031-02-23', '2031-03-04', '2031-03-07', 3],
            // P-454: 03-02 -> 03-05 (was 03-06): the moved end must not fall on the Saturday 03-08, a day the shop is shut.
            'only the pickup in the past' => ['2031-03-02', '2031-03-05', '2031-03-04', '2031-03-07', 3],
            'both dates in the future' => ['2031-03-10', '2031-03-12', '2031-03-10', '2031-03-12', 2],
        ];
    }

    #[DataProvider('threeCases')]
    public function test_the_price_is_for_the_dates_the_answer_names_and_the_text_goes_with_them(string $from, string $to, string $pricedFrom, string $pricedTo, int $days): void
    {
        $moved = $from !== $pricedFrom;
        // The price of the period the answer names, asked as a plain future period: the number must be that one.
        $plain = $this->ask($pricedFrom, $pricedTo);
        $this->assertFalse(isset($plain['corrected']), 'a future period is asked about with no extra field');

        foreach (['' => self::UK, '/ru' => self::RU] as $prefix => $text) {
            $answer = $this->ask($from, $to, $prefix);

            $this->assertSame($days, $answer['days']);
            $this->assertSame($plain['total'], $answer['total'], 'the number is the price of the moved period');
            if ($moved) {
                $this->assertTrue($answer['corrected']);
                $this->assertSame([$pricedFrom, $pricedTo], [$answer['from'], $answer['to']]);
                $this->assertNotSame([$from, $to], [$answer['from'], $answer['to']], 'not the dates that were sent');
            } else {
                $this->assertSame(['days', 'days_text', 'deposit', 'deposit_part', 'deposit_text', 'total', 'unit_price', 'weekend'], collect($answer)->keys()->sort()->values()->all(), 'nothing changed, nothing added');
            }

            // The words that go with the number travel in the page that holds the form, in its language.
            $page = $this->get($this->at($prefix.'/product/pd-tent/'))->assertOk()->getContent();
            $this->assertStringContainsString('data-text-past="'.$text.'"', $page);
        }
    }

    public function test_today_and_the_edges_around_it(): void
    {
        $this->assertSame(['from' => '2031-03-04', 'to' => '2031-03-06', 'corrected' => false], $this->fix('2031-03-04', '2031-03-06'), 'today is not the past');
        $this->assertSame(['from' => '2031-03-04', 'to' => '2031-03-04', 'corrected' => true], $this->fix('2031-03-03', '2031-03-03'), 'a one-day period keeps being one day');
        $this->assertSame(['from' => '2031-03-04', 'to' => '2031-03-06', 'corrected' => true], $this->fix('2031-03-03', '2031-03-05'), 'a pickup yesterday');

        // 23:30 UTC on the 4th is already the 5th at the rental point (Kyiv): "today" is the point's day.
        $this->travelTo('2031-03-04 23:30:00');
        $this->assertSame('2031-03-05', $this->fix('2031-03-04', '2031-03-05')['from']);
    }

    public function test_the_request_goes_through_the_cart_and_the_checkout_with_the_moved_dates(): void
    {
        $this->post($this->at('/cart/add/'), ['product' => 'pd-tent', 'from' => '2031-02-20', 'to' => '2031-02-23', 'quantity' => 2])->assertStatus(303)->assertRedirect($this->at('/cart/'));
        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('class="cart__corrected"', $cart);
        $this->assertStringContainsString(self::UK, $cart);
        $this->assertStringNotContainsString('class="cart__invalid"', $cart, 'a corrected period is not a refused one');
        $this->assertStringNotContainsString(self::UK, $this->get($this->at('/cart/'))->getContent(), 'the sentence is said once');

        $this->post($this->at('/checkout/'), ['name' => 'Тест Покупець', 'phone' => '+38 (050) 123-45-67', 'email' => ''])->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/checkout/success/'));

        $order = Order::query()->where('channel', 'site')->latest('id')->firstOrFail();
        $booking = RentalBooking::query()->where('order_id', $order->id)->sole();
        $this->assertSame(['2031-03-04', '2031-03-07', 2], [$booking->date_from->toDateString(), $booking->date_to->toDateString(), (int) $booking->quantity]);
    }

    public function test_a_future_period_is_added_as_it_is_and_the_cart_says_nothing(): void
    {
        $this->post($this->at('/cart/add/'), ['product' => 'pd-tent', 'from' => '2031-03-10', 'to' => '2031-03-12', 'quantity' => 1])->assertRedirect($this->at('/cart/'));

        $cart = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringNotContainsString('class="cart__corrected"', $cart);
        // P-493: the cart's item cell says the two dates separately now («Берете», «Здаєте») instead of a span.
        $this->assertStringContainsString(ShopTime::span('2031-03-10', '2031-03-10'), $cart, 'the pickup date as it was sent');
        $this->assertStringContainsString(ShopTime::span('2031-03-12', '2031-03-12'), $cart, 'and the return date');
    }
}
