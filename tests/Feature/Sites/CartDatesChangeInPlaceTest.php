<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-628 (the owner's usability note of 03.11): the dates of a rental are changed in the CART, where the
 * visitor is looking, and not on another page he has to find his way back from.
 *
 * Two things make that honest, and both are asked here. The dates are judged by the shop's own calendar,
 * the way the calculator judges them (P-387 moves a period that starts in the past, P-454 refuses what
 * cannot be moved, the weekend minimum applies) - the cart is not a second set of rules. And the numbers
 * are the SERVER's: the days that are billed and the price of the new period come from the tariff
 * (P-508 - three days are not three times one day), never from the browser.
 *
 * What this address does not do is ask whether the thing is free on the new days. The storefront says
 * nothing about the park (ADR 0010), and putting a thing INTO the cart never asked either (P-341); a cart
 * that refused new dates on those grounds would be the first place on the site to leak the fleet.
 */
class CartDatesChangeInPlaceTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $product = $this->product('p628-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
    }

    /** @return string the id of the one line in the cart */
    private function rented(string $from = '2031-07-14', string $to = '2031-07-17'): string
    {
        $this->post($this->at('/cart/add/'), ['product' => 'p628-tent', 'from' => $from, 'to' => $to, 'quantity' => 1])->assertRedirect();

        return (string) array_key_first((array) session('prokat.cart'));
    }

    public function test_the_card_carries_the_editor_and_it_needs_no_script(): void
    {
        $this->rented();

        $page = $this->get($this->at('/cart/'))->assertOk()->getContent();

        $this->assertStringContainsString('<details class="cart__dates">', $page, 'a disclosure, which says aria-expanded of its own');
        $this->assertStringContainsString('Змінити дати', $page);
        $this->assertMatchesRegularExpression('~<form method="post" action="/cart/dates/"~', $page, 'a form, so it works with no script at all');
        $this->assertStringContainsString('name="from" value="2031-07-14"', $page, 'the fields start at the dates the line holds');
        $this->assertStringContainsString('name="to" value="2031-07-17"', $page);
    }

    public function test_new_dates_are_saved_and_the_page_prices_the_new_period_from_the_tariff(): void
    {
        $id = $this->rented();

        $this->post($this->at('/cart/dates/'), ['line' => $id, 'from' => '2031-07-14', 'to' => '2031-07-21'])->assertRedirect();

        $cart = (array) session('prokat.cart');
        $this->assertSame('2031-07-14', $cart[$id]['from']);
        $this->assertSame('2031-07-21', $cart[$id]['to']);

        // Seven billed days: the tariff's own row for seven (700), not a day rate times seven.
        $page = $this->get($this->at('/cart/'))->assertOk()->getContent();
        $this->assertStringContainsString('700 грн', $page);
    }

    public function test_a_period_in_the_past_is_moved_by_the_same_rules_the_calculator_uses(): void
    {
        $id = $this->rented();

        $this->post($this->at('/cart/dates/'), ['line' => $id, 'from' => '2020-01-02', 'to' => '2020-01-06'])->assertRedirect();

        $cart = (array) session('prokat.cart');
        $this->assertNotSame('2020-01-02', $cart[$id]['from'], 'a period that starts in the past is moved, as P-387 moves it');
        $this->assertGreaterThanOrEqual(date('Y-m-d'), $cart[$id]['from']);
    }

    public function test_dates_that_are_not_dates_change_nothing_and_the_page_says_so(): void
    {
        $id = $this->rented();
        $before = (array) session('prokat.cart');

        foreach ([['', '2031-07-21'], ['нечисло', '2031-07-21'], ['2031-07-21', '2031-07-14']] as [$from, $to]) {
            $this->post($this->at('/cart/dates/'), ['line' => $id, 'from' => $from, 'to' => $to])->assertRedirect();
            $this->assertSame($before, (array) session('prokat.cart'), "from={$from} to={$to}");
        }

        $this->assertStringContainsString('Перевірте дати', $this->get($this->at('/cart/'))->getContent());
    }

    public function test_a_line_that_is_not_in_the_cart_changes_nothing(): void
    {
        $this->rented();
        $before = (array) session('prokat.cart');

        $this->post($this->at('/cart/dates/'), ['line' => 'nosuchline', 'from' => '2031-07-14', 'to' => '2031-07-21'])->assertRedirect();

        $this->assertSame($before, (array) session('prokat.cart'));
    }

    public function test_a_script_is_answered_with_the_new_dates_the_days_and_the_price(): void
    {
        $id = $this->rented();

        $answer = $this->postJson($this->at('/cart/dates/'), ['line' => $id, 'from' => '2031-07-14', 'to' => '2031-07-21'])->assertOk();

        $answer->assertJsonPath('line.id', $id);
        $answer->assertJsonPath('line.days', '7 днів');
        $answer->assertJsonPath('line.total', '700 грн');
        $this->assertIsString($answer->json('line.pickup'));
    }
}
