<?php

namespace Tests\Feature\Sites;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Catalogue\RentalCalculation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-624: the calculator has TWO roads to one number, and this is the one that works without JavaScript.
 *
 * Its form is a plain GET to the product page itself, so a visitor whose script did not load presses the
 * button and the SERVER prints the price, the billed days and the deposit for his dates. With a script the
 * same form never travels - `onsubmit="return false"` is itself JavaScript, so it cancels the journey only
 * where there is one, and the fetch of P-606 answers while he types (ADR 0033: the page works, the script
 * makes it quicker).
 *
 * The arithmetic is ONE place for both roads ({@see RentalCalculation}): two
 * roads to one number is how two numbers are born.
 */
class CalculatorWithoutAScriptTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function priced(string $slug = 'p624'): void
    {
        $product = $this->product($slug);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 3700, 'is_available' => true, 'sort' => 0]);
    }

    private function page(string $query = ''): string
    {
        return $this->get($this->at('/product/p624/'.$query))->assertOk()->getContent();
    }

    public function test_the_form_is_a_real_get_to_the_page_itself_and_the_button_is_a_submit(): void
    {
        $this->priced();

        $html = $this->page();

        $this->assertStringContainsString('<form class="calculator__form" method="get" action="/product/p624/"', $html, 'the form travels to this page');
        $this->assertStringContainsString('onsubmit="return false"', $html, 'and is cancelled only where there is a script');
        $this->assertStringContainsString('class="btn calculator__count"', $html, 'the button that presses without one');
        $this->assertMatchesRegularExpression('~data-calculator-result hidden>~', $html, 'nothing is answered on a first visit');
    }

    public function test_the_server_prints_the_price_the_days_and_the_deposit_for_the_dates_in_the_address(): void
    {
        $this->priced();

        // 14 July 2031 is a Monday and 19 July a Saturday, so the weekend rule moves the return to the
        // Monday and the period is SEVEN billed days - the same correction the fetch road makes, from the
        // same one place. The price is the tariff's own row for seven, not a day rate times seven (P-508).
        $html = $this->page('?from=2031-07-14&to=2031-07-19&quantity=1');

        $this->assertStringNotContainsString('data-calculator-result hidden>', $html, 'the panel is open');
        $this->assertMatchesRegularExpression('~data-calculator-total>700 грн</strong>~u', $html, 'the price of seven days from the tariff');
        $this->assertMatchesRegularExpression('~data-calculator-days>за 7 днів</span>~u', $html, 'and the days that are billed, in words (P-474)');
        $this->assertStringContainsString('3 700 грн', $html, 'the deposit of one unit');
        $this->assertMatchesRegularExpression('~data-calculator-unit-row hidden~', $html, 'at one thing the per-unit line still repeats the total');
    }

    public function test_more_than_one_thing_multiplies_the_price_and_the_deposit_and_shows_the_per_unit_line(): void
    {
        $this->priced();

        $html = $this->page('?from=2031-07-14&to=2031-07-19&quantity=2');

        $this->assertMatchesRegularExpression('~data-calculator-total>1 400 грн</strong>~u', $html);
        $this->assertMatchesRegularExpression('~data-calculator-unit>700 грн</span>~u', $html, 'and what one of them costs');
        $this->assertStringNotContainsString('data-calculator-unit-row hidden', $html, 'the per-unit line is shown above one thing');
        // P-464: the deposit follows the quantity, as the cart counts it.
        $this->assertStringContainsString('7 400 грн', $html, 'the deposit of two units');
    }

    public function test_a_period_in_the_past_is_moved_and_the_page_says_so(): void
    {
        $this->priced();

        $html = $this->page('?from=2020-01-02&to=2020-01-06&quantity=1');

        $this->assertStringNotContainsString('data-calculator-note hidden', $html, 'the note speaks');
        $this->assertStringContainsString('Неможливо оформити оренду на минулі дати', $html, "legacy's own words (P-387)");
    }

    public function test_a_query_that_is_not_three_good_values_answers_nothing_and_the_page_is_as_it_was(): void
    {
        $this->priced();

        foreach (['?from=2031-07-14', '?from=2031-07-14&to=2031-07-19', '?from=нечисло&to=2031-07-19&quantity=1', '?from=2031-07-19&to=2031-07-14&quantity=1', '?from=2031-07-14&to=2031-07-19&quantity=0'] as $query) {
            $html = $this->page($query);
            $this->assertMatchesRegularExpression('~data-calculator-result hidden>~', $html, "{$query}: no answer");
        }

        // A pair the wrong way round is REFUSED rather than ignored: the visitor is told, as the fetch road tells him.
        $this->assertStringContainsString('Перевірте дати й кількість.', $this->page('?from=2031-07-19&to=2031-07-14&quantity=1'));
    }
}
