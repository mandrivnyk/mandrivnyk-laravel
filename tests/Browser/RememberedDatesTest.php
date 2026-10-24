<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalSetting;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Sites\Support\RentalDates;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-455: the dates are typed once. In a real Chrome: the pickup field opens filled with the server's earliest day (and the
 * return stays empty); a period picked on one product is on the next one without typing; what is remembered is checked again
 * and forgotten when it went stale (a past day, a closed weekday, a closed date); with no storage at all the calculator
 * still prices; the only key in storage holds the two dates and nothing else. 2031-03-17 is a Monday, 03-19 a Wednesday,
 * 03-15 a Saturday, 03-24 a Monday.
 */
class RememberedDatesTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const KEY = 'prokat-v2-rental-dates';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['remember-one', 'remember-two'] as $slug) {
            $product = $this->product($slug);
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 3]);
            foreach ([1 => 100, 2 => 150, 3 => 300] as $day => $price) {
                $tariff->tiers()->create(['day' => $day, 'price' => $price]);
            }
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '4000', 'is_available' => true, 'sort' => 0]);
        }
    }

    private function page(string $slug): string
    {
        return 'http://'.config('sites.prokat.host').':8000/product/'.$slug.'/';
    }

    private function field(Browser $browser, string $name): string
    {
        return (string) $browser->value('[data-calculator] input[name='.$name.']');
    }

    private function stored(Browser $browser): mixed
    {
        return $browser->script('return window.localStorage.getItem("'.self::KEY.'");')[0];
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

    /** A page of the same origin with no calculator: storage can be set there without a running script writing over it. */
    private function onTheShopRoot(Browser $browser): Browser
    {
        return $browser->visit('http://'.config('sites.prokat.host').':8000/robots.txt');
    }

    /** Opens a clean page: storage emptied first, then the page loaded again as a first visit. */
    private function firstVisit(Browser $browser, string $slug = 'remember-one'): void
    {
        $this->onTheShopRoot($browser)->script('window.localStorage.clear();');
        $browser->visit($this->page($slug))->assertPresent('[data-calculator]');
    }

    /** A visit with the given memory put in storage first. */
    private function visitRemembering(Browser $browser, string $memory, string $slug = 'remember-one'): void
    {
        $this->onTheShopRoot($browser)->script('window.localStorage.setItem("'.self::KEY.'", '.json_encode($memory).');');
        $browser->visit($this->page($slug))->assertPresent('[data-calculator]');
    }

    public function test_the_pickup_field_is_not_empty_on_the_first_visit_and_the_return_is(): void
    {
        $this->browse(function (Browser $browser) {
            $this->firstVisit($browser);
            $browser->scrollIntoView('[data-calculator]')->screenshot('remembered-first-visit');

            $this->assertSame(RentalDates::earliest(), $this->field($browser, 'from'));
            $this->assertSame('', $this->field($browser, 'to'), 'the return is not guessed');
            $this->assertFalse($browser->element('[data-calculator-result]')->isDisplayed(), 'one date is not a price');
            $this->assertNull($this->stored($browser), 'a prefilled field is not a choice: nothing is remembered yet');
        });
    }

    public function test_the_field_takes_the_servers_day_not_the_visitors_today(): void
    {
        // The server prints the Monday on a Saturday (EarliestPickupDayTest). Here: the script puts into the field what the page printed.
        $this->browse(function (Browser $browser) {
            $this->firstVisit($browser);
            $browser->script(<<<'JS'
                document.querySelector('[data-calculator]').dataset.earliest = '2031-03-17';
                const again = document.createElement('script');
                again.src = '/js/calculator.js?again=1';
                document.body.appendChild(again);
            JS);
            $browser->waitUsing(10, 100, fn () => $this->field($browser, 'from') === '2031-03-17');
            $this->assertSame('2031-03-17', $this->field($browser, 'from'));
        });
    }

    public function test_dates_picked_on_one_product_are_on_the_next_without_typing(): void
    {
        $this->browse(function (Browser $browser) {
            $this->firstVisit($browser, 'remember-one');
            $this->pick($browser, '2031-03-17', '2031-03-19');
            $browser->waitFor('[data-calculator-result]:not([hidden])', 10);

            $this->assertSame('{"from":"2031-03-17","to":"2031-03-19"}', $this->stored($browser), 'dates and nothing else');
            $this->assertSame([self::KEY], $browser->script('return Object.keys(window.localStorage);')[0], 'the only key');

            $browser->visit($this->page('remember-two'))->assertPresent('[data-calculator]')->waitFor('[data-calculator-result]:not([hidden])', 10);
            $browser->scrollIntoView('[data-calculator]')->screenshot('remembered-second-product');
            $this->assertSame('2031-03-17', $this->field($browser, 'from'));
            $this->assertSame('2031-03-19', $this->field($browser, 'to'));
            $this->assertSame('150 грн', trim($browser->element('[data-calculator] [data-calculator-total]')->getText()), 'and priced at once (two days, the second at 150)');
        });
    }

    public function test_a_correction_the_server_made_is_what_is_remembered(): void
    {
        $this->browse(function (Browser $browser) {
            $this->firstVisit($browser);
            $this->pick($browser, '2031-03-15', '2031-03-16'); // Saturday - Sunday becomes Friday - Monday
            $browser->waitFor('[data-calculator-note]:not([hidden])', 10);
            $browser->waitUsing(10, 100, fn () => $this->stored($browser) !== null);

            $this->assertSame('{"from":"2031-03-14","to":"2031-03-17"}', $this->stored($browser));
        });
    }

    public function test_a_stale_memory_is_forgotten_and_not_shown(): void
    {
        RentalSetting::create(['blocked_dates' => ['2031-03-24']]);

        $this->browse(function (Browser $browser) {
            $stale = [
                'a past day' => '{"from":"2020-03-16","to":"2020-03-18"}',
                'a day that is closed (a Saturday)' => '{"from":"2031-03-15","to":"2031-03-19"}',
                'a closed date' => '{"from":"2031-03-24","to":"2031-03-26"}',
                'a return before the pickup' => '{"from":"2031-03-19","to":"2031-03-17"}',
                'not a date' => '{"from":"2031-02-30","to":"2031-03-17"}',
                'not json' => 'nonsense{',
                'foreign keys' => '[]',
            ];
            foreach ($stale as $why => $memory) {
                $this->visitRemembering($browser, $memory);

                $this->assertSame(RentalDates::earliest(), $this->field($browser, 'from'), $why.': the pickup is the earliest day');
                $this->assertSame('', $this->field($browser, 'to'), $why.': the return is empty');
                $this->assertNull($this->stored($browser), $why.': forgotten');
            }
        });
    }

    public function test_without_storage_the_calculator_still_prices(): void
    {
        $this->browse(function (Browser $browser) {
            $this->firstVisit($browser);
            $browser->script(<<<'JS'
                Storage.prototype.getItem = function () { throw new Error('no storage'); };
                Storage.prototype.setItem = function () { throw new Error('no storage'); };
                Storage.prototype.removeItem = function () { throw new Error('no storage'); };
                const again = document.createElement('script');
                again.src = '/js/calculator.js?again=2';
                document.body.appendChild(again);
            JS);
            $browser->waitUsing(10, 100, fn () => $this->field($browser, 'from') !== '');
            $this->assertSame(RentalDates::earliest(), $this->field($browser, 'from'), 'still filled');

            $this->pick($browser, '2031-03-17', '2031-03-19');
            $browser->waitFor('[data-calculator-result]:not([hidden])', 10);
            $this->assertSame('150 грн', trim($browser->element('[data-calculator] [data-calculator-total]')->getText()));
        });
    }
}
