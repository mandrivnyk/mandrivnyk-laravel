<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\RentalDates;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-454: the visitor asks for a Saturday and a Sunday in a real Chrome, and the page puts Friday and Monday in the fields,
 * says WHY in a sentence, and prints two billed days at the price of day two. The rule is the server's
 * ({@see RentalDates}); this holds what the page does with its answer. The dates are far
 * in the future, so the real clock under the browser does not matter: 2031-03-14 is a Friday, 03-15 a Saturday,
 * 03-16 a Sunday, 03-17 a Monday, 03-19 a Wednesday, 03-21 a Friday.
 *
 * Tiers: 100 a day, but day 2 is 150 (the weekend rate), so that "two days at price_2" cannot be mistaken for
 * "four days" (400) or for "two days at a straight line" (200).
 */
class RentalDatesAreCorrectedTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const SLUG = 'dates-browser';

    protected function setUp(): void
    {
        parent::setUp();

        $product = $this->product(self::SLUG);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 7]);
        foreach ([1 => 100, 2 => 150, 3 => 300, 4 => 400, 5 => 500, 6 => 600, 7 => 700] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '4000', 'is_available' => true, 'sort' => 0]);
    }

    private function page(): string
    {
        return 'http://'.config('sites.prokat.host').':8000/product/'.self::SLUG.'/';
    }

    private function pick(Browser $browser, string $from, string $to): void
    {
        $browser->script(<<<JS
            const form = document.querySelector('[data-calculator] form');
            form.elements.from.value = '{$from}';
            form.elements.to.value = '{$to}';
            form.elements.to.dispatchEvent(new Event('change', { bubbles: true }));
        JS);
    }

    private function shown(Browser $browser, string $selector): string
    {
        return trim($browser->element('[data-calculator] '.$selector)->getText());
    }

    public function test_a_saturday_to_a_sunday_becomes_friday_to_monday_with_the_reason_and_two_days_at_price_two(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->visit($this->page())->assertPresent('[data-calculator]');
            $this->pick($browser, '2031-03-15', '2031-03-16');
            $browser->waitFor('[data-calculator-note]:not([hidden])', 10)->scrollIntoView('[data-calculator]')->screenshot('dates-saturday-to-sunday');

            $this->assertSame('2031-03-14', $browser->value('[data-calculator] input[name=from]'), 'the field holds the Friday');
            $this->assertSame('2031-03-17', $browser->value('[data-calculator] input[name=to]'), 'and the Monday');
            $note = $this->shown($browser, '[data-calculator-note]');
            $this->assertStringContainsString(__('sites.calculator.weekend_corrected', [], 'uk'), $note, 'the reason is said');
            $this->assertStringNotContainsString(__('sites.calculator.weekend', [], 'uk'), $note, 'and not said twice');
            $this->assertSame('за 2 дні', $this->shown($browser, '[data-calculator-days]'), 'two billed days, not four - with the unit in words (P-474)');
            $this->assertSame('150 грн', $this->shown($browser, '[data-calculator-total]'), 'the price of day two');
        });
    }

    public function test_a_saturday_start_and_a_saturday_return_move_to_the_monday_and_the_note_says_the_schedule(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->visit($this->page());
            $this->pick($browser, '2031-03-15', '2031-03-19');
            $browser->waitFor('[data-calculator-note]:not([hidden])', 10)->scrollIntoView('[data-calculator]')->screenshot('dates-saturday-start');

            $this->assertSame('2031-03-17', $browser->value('[data-calculator] input[name=from]'));
            $this->assertSame('2031-03-21', $browser->value('[data-calculator] input[name=to]'));
            $this->assertStringContainsString(__('sites.calculator.schedule_corrected', [], 'uk'), $this->shown($browser, '[data-calculator-note]'));
            $this->assertSame('за 4 дні', $this->shown($browser, '[data-calculator-days]'));
        });
    }

    public function test_a_period_the_shop_takes_is_left_alone_and_the_page_is_silent(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->visit($this->page());
            $this->pick($browser, '2031-03-17', '2031-03-19');
            $browser->waitFor('[data-calculator-result]:not([hidden])', 10);

            $this->assertSame('2031-03-17', $browser->value('[data-calculator] input[name=from]'));
            $this->assertSame('2031-03-19', $browser->value('[data-calculator] input[name=to]'));
            $this->assertFalse($browser->element('[data-calculator-note]')->isDisplayed(), 'nothing to say');
        });
    }
}
