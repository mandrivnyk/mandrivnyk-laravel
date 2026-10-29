<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Http\Request;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-411: the one place where a number for the buyer is counted in the browser. tests/Feature/Sites/CalculatorTest
 * checks the server's JSON; here the page is opened in a real Chrome and asked what it SHOWS. Three claims about
 * the display, no more: the plain period prints the server's numbers (P-340), a period from the past is moved
 * and the page says so (P-387), the purchase offer is seen only when the rental reaches the threshold (P-389).
 *
 * The reference is the server's own answer for the same period, got in-process from the application kernel
 * (another road than the one the number took to the screen), and money is written the way the script writes it.
 * Every wait is for a condition: the blocks are `hidden` until the answer comes, and that is what is waited for.
 *
 * The product: tiers of 100 per day (3 days 300, 10 days 700 + 3 x 55 = 865), a used variant of 1000, so the
 * threshold is 700 and neither period stands on it.
 */
class CalculatorShowsItsAnswerTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const SLUG = 'calc-browser';

    private const SHORT = ['2031-03-04', '2031-03-07'];   // Tuesday to Friday: 3 days, no weekend

    private const LONG = ['2031-03-04', '2031-03-14'];    // Tuesday to Friday: 10 days

    private function productWithUsedPrice(): CatalogueProduct
    {
        $product = $this->product(self::SLUG);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 7]);
        foreach (range(1, 7) as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => $day * 100]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => '4000', 'is_available' => true, 'sort' => 0]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => '1000', 'is_available' => true, 'sort' => 1]);

        return $product;
    }

    private function page(): string
    {
        return 'http://'.config('sites.prokat.host').':8000/product/'.self::SLUG.'/';
    }

    /** @return array<string, mixed> */
    private function serverSays(string $from, string $to): array
    {
        $request = Request::create($this->at('/product/'.self::SLUG.'/calculate/'), 'POST', ['from' => $from, 'to' => $to, 'quantity' => 1], server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $this->app->handle($request);
        $this->assertSame(200, $response->getStatusCode());

        return json_decode($response->getContent(), true);
    }

    private function money(int $value): string
    {
        return number_format($value, 0, '', ' ').' '.__('sites.calculator.currency', [], 'uk');
    }

    /** The dates go in as a visitor's pick does: the value, then the event the field raises. */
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

    public function test_a_plain_period_prints_the_servers_numbers_on_the_screen(): void
    {
        $this->productWithUsedPrice();
        [$from, $to] = self::SHORT;
        $server = $this->serverSays($from, $to);

        $this->browse(function (Browser $browser) use ($from, $to, $server) {
            $browser->visit($this->page())->assertPresent('[data-calculator]');
            $this->assertFalse($browser->element('[data-calculator-result]')->isDisplayed(), 'nothing is printed before an answer');

            $this->pick($browser, $from, $to);
            $browser->waitFor('[data-calculator-result]:not([hidden])', 10)->scrollIntoView('[data-calculator]')->screenshot('calculator-plain-period');

            $this->assertSame(['days' => 3, 'unit' => 300, 'total' => 300, 'deposit' => 1000], ['days' => $server['days'], 'unit' => $server['unit_price'], 'total' => $server['total'], 'deposit' => $server['deposit']], 'the reference itself is the fixture');
            $this->assertSame('за 3 дні', $this->shown($browser, '[data-calculator-days]'), 'the badge says the unit, not a bare number (P-474)');
            // P-567: the owner's decision of 26.10 (P-508) - the per-unit line shows only ABOVE one thing, at one it repeats the total.
            // The test used to read its text at quantity 1, where the row is hidden and getText() is empty; the figure is now read at 2.
            $this->assertFalse($browser->element('[data-calculator-unit-row]')->isDisplayed(), 'at one thing the per-unit line is hidden');
            $this->assertSame($this->money($server['total']), $this->shown($browser, '[data-calculator-total]'));
            $this->assertSame($this->money($server['deposit']), $this->shown($browser, '[data-calculator-deposit]'));
            $this->assertFalse($browser->element('[data-calculator-note]')->isDisplayed(), 'a plain period has nothing to say');

            // P-464 (owner, 25.10): the deposit multiplied by the quantity; P-567: the WORDS are P-492's (owner, 26.10) - one text everywhere, the SHORT
            // document names, the same ones the tile prints - not the long names of P-464. The deposit line as production prints it, and the deposit multiplied by the quantity (fixture: used 1 000).
            $this->assertSame('АБО вод. посв. + 500 грн АБО закорд. паспорт (біом.) + 500 грн', $this->shown($browser, '[data-calculator-deposit-docs]'));
            $this->assertSame('1 000 грн', $this->shown($browser, '[data-calculator-deposit]'));
            $browser->script("const q = document.querySelector('[data-calculator] form').elements.quantity; q.value = '2'; q.dispatchEvent(new Event('input', { bubbles: true })); q.dispatchEvent(new Event('change', { bubbles: true }));");
            $browser->waitUsing(10, 100, fn () => $this->shown($browser, '[data-calculator-deposit]') === '2 000 грн', 'the deposit follows the quantity');
            $this->assertTrue($browser->element('[data-calculator-unit-row]')->isDisplayed(), 'above one thing the per-unit line is shown');
            $this->assertSame($this->money($server['unit_price']), $this->shown($browser, '[data-calculator-unit]'), 'and it is the price of one thing, the server\'s own');
            $this->assertSame('АБО вод. посв. + 1 000 грн АБО закорд. паспорт (біом.) + 1 000 грн', $this->shown($browser, '[data-calculator-deposit-docs]'));
            $browser->screenshot('calculator-deposit-quantity-2');
        });
    }

    public function test_a_period_from_the_past_is_shown_moved_and_the_page_says_so(): void
    {
        $this->productWithUsedPrice();
        $server = $this->serverSays('2001-03-05', '2001-03-08');
        $this->assertTrue($server['corrected'], 'the fixture really is a past period');
        // P-454: "the earliest day" is today only on a day the shop is open; on a Saturday or a Sunday it is the Monday. The app under the
        // browser runs on the real clock, so the expectation is computed from it instead of being pinned.
        $earliest = new \DateTimeImmutable('today', new \DateTimeZone(config('shop.timezone')));
        while (! in_array((int) $earliest->format('w'), [1, 2, 3, 4, 5], true)) {
            $earliest = $earliest->modify('+1 day');
        }
        $this->assertSame($earliest->format('Y-m-d'), $server['from'], 'moved to the earliest open day');

        $this->browse(function (Browser $browser) use ($server) {
            $browser->visit($this->page());
            $this->pick($browser, '2001-03-05', '2001-03-08');
            $browser->waitFor('[data-calculator-note]:not([hidden])', 10)->scrollIntoView('[data-calculator]')->screenshot('calculator-past-period');

            $this->assertSame($server['from'], $browser->value('[data-calculator] input[name=from]'), 'the field now holds the moved start');
            $this->assertSame($server['to'], $browser->value('[data-calculator] input[name=to]'), 'and the moved end');
            $this->assertStringContainsString(__('sites.calculator.past_corrected', [], 'uk'), $this->shown($browser, '[data-calculator-note]'));
            $this->assertSame($server['days_text'], $this->shown($browser, '[data-calculator-days]'), 'the badge is the price of the dates in the fields, with its unit (P-474)');
            $this->assertSame(trans_choice('sites.product.days', $server['days'], ['count' => $server['days']], 'uk'), $server['days_text'], 'and the unit is the language file\'s own');
            $this->assertSame($this->money($server['total']), $this->shown($browser, '[data-calculator-total]'));
        });
    }

    public function test_the_purchase_offer_is_seen_only_when_the_rental_reaches_the_threshold(): void
    {
        $this->productWithUsedPrice();
        $short = $this->serverSays(...self::SHORT);
        $long = $this->serverSays(...self::LONG);
        $this->assertArrayNotHasKey('offer', $short, 'the short period stays below 70 % of 1000');
        $this->assertTrue($long['offer'], 'the long one is over it');

        $this->browse(function (Browser $browser) use ($long) {
            $browser->visit($this->page());
            $this->assertFalse($browser->element('[data-calculator-offer]')->isDisplayed(), 'hidden before any answer');

            $this->pick($browser, ...self::SHORT);
            $browser->waitFor('[data-calculator-result]:not([hidden])', 10);
            $this->assertFalse($browser->element('[data-calculator-offer]')->isDisplayed(), 'an answer has come and the offer is still not shown');

            $this->pick($browser, ...self::LONG);
            $browser->waitFor('[data-calculator-offer]:not([hidden])', 10)->scrollIntoView('[data-calculator]')->screenshot('calculator-purchase-offer');

            $this->assertTrue($browser->element('[data-calculator-offer]')->isDisplayed());
            $this->assertSame($this->money($long['total']), $this->shown($browser, '[data-calculator-total]'), 'the answer on the screen is the long one');
            $this->assertStringContainsString(__('sites.calculator.offer_title', [], 'uk'), $this->shown($browser, '[data-calculator-offer]'));
            $this->assertStringContainsString(__('sites.calculator.offer_text', [], 'uk'), $this->shown($browser, '[data-calculator-offer]'));
        });
    }
}
