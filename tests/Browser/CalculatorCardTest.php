<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-508: the parts of the rental card that only a browser can answer for - the stepper, the per-unit line that
 * shows only above one thing, the badge with the billed days, and the two dates becoming a column on a narrow
 * screen (both of the owner's mock-ups show that).
 */
class CalculatorCardTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function priced(): void
    {
        $product = $this->product('p508-card', uk: 'Намет для картки');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 3700, 'is_available' => true, 'sort' => 0]);
    }

    private function url(): string
    {
        return 'http://'.config('sites.prokat.host').':8000/product/p508-card/';
    }

    public function test_the_stepper_moves_the_number_and_never_below_one(): void
    {
        $this->priced();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $browser->visit($this->url())->assertPresent('.calculator__stepper');

            $browser->clickClearOfTheBar('[data-calculator-more]')->clickClearOfTheBar('[data-calculator-more]');
            $this->assertSame('3', $browser->value('input[name="quantity"]'));
            $browser->clickClearOfTheBar('[data-calculator-less]')->clickClearOfTheBar('[data-calculator-less]')->clickClearOfTheBar('[data-calculator-less]');
            $this->assertSame('1', $browser->value('input[name="quantity"]'), 'never below one');

            // and the field is still a field: typing into it works, so the stepper is an addition and not the only way
            $browser->type('quantity', '4');
            $this->assertSame('4', $browser->value('input[name="quantity"]'));
            $browser->screenshot('p508-stepper-1280');
        });
    }

    public function test_the_badge_says_the_billed_days_and_the_per_unit_line_only_above_one_thing(): void
    {
        $this->priced();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            // A date field is filled the way a browser fills it - the value and the event - because a native
            // `input[type=date]` does not take typed text the way a text field does (the lesson of P-412).
            $browser->visit($this->url())->assertPresent('[data-calculator]');
            $browser->script(<<<'JS'
                const set = (name, value) => {
                    const el = document.querySelector(`[data-calculator] input[name="${name}"]`);
                    el.value = value;
                    el.dispatchEvent(new Event('input', {bubbles: true}));
                    el.dispatchEvent(new Event('change', {bubbles: true}));
                };
                set('from', '2031-11-04');
                set('to', '2031-11-09');
            JS);
            $browser->waitUntilMissing('[data-calculator-result][hidden]', 10)->pause(500);
            // P-623: the block is shown by the FIRST answer, and the first answer to this pair is a 422 with a
            // reason - the shop is closed on that date and the calculator moves the period (the note below says
            // so). The numbers arrive with the second. Waiting for the block alone reads between the two, which
            // is what made this read empty on the solar page, where the page is heavier and the gap wider.
            $browser->waitUntil("document.querySelector('[data-calculator-total]').textContent.trim() !== ''", 10);

            $m = $browser->script(<<<'JS'
                const root = document.querySelector('[data-calculator]');
                const unit = root.querySelector('[data-calculator-unit-row]');
                return [{days: root.querySelector('[data-calculator-days]').textContent.trim(),
                         total: root.querySelector('[data-calculator-total]').textContent.trim(),
                         deposit: root.querySelector('[data-calculator-deposit]').textContent.trim(),
                         docs: root.querySelector('[data-calculator-deposit-docs]').textContent.replace(/\s+/g, ' ').trim(),
                         names: root.querySelectorAll('[data-calculator-deposit-docs] .deposit__name').length,
                         // P-623: what the calculator SAID, if anything - an empty total with a message in the
                         // note means the server refused the pair, and the number alone would not say so.
                         note: (root.querySelector('[data-calculator-note]') || {textContent: ''}).textContent.trim(),
                         unitHidden: unit.hidden}];
            JS)[0][0];
            fwrite(STDERR, "\nP-508 one thing: days badge \"{$m['days']}\", total {$m['total']}, deposit {$m['deposit']} {$m['docs']} (names in spans: {$m['names']}), per-unit hidden: ".var_export($m['unitHidden'], true).", note \"{$m['note']}\"\n");

            $this->assertSame('за 6 днів', $m['days'], 'the badge says the unit, not a bare number (P-474)');
            $this->assertTrue($m['unitHidden'], 'at one thing the per-unit line repeats the total, so it is hidden');
            $this->assertStringContainsString('АБО вод. посв.', $m['docs'], 'the deposit plate was updated by the answer');
            $this->assertSame(2, $m['names'], 'and the names kept their own spans, so neither tears mid-phrase');

            $browser->clickClearOfTheBar('[data-calculator-more]')->waitUntilMissing('[data-calculator-unit-row][hidden]', 10)->pause(700);
            $after = $browser->script('const u = document.querySelector("[data-calculator-unit-row]"); return [{hidden: u.hidden, quantity: document.querySelector("input[name=quantity]").value, total: document.querySelector("[data-calculator-total]").textContent.trim(), text: u.textContent.replace(/\s+/g, " ").trim()}];')[0][0];
            fwrite(STDERR, "P-508 two things: quantity {$after['quantity']}, total {$after['total']}, per-unit hidden ".var_export($after['hidden'], true).", line \"{$after['text']}\"\n");
            $this->assertFalse($after['hidden'], 'above one thing it is the only place the price of a single thing is visible');
            $browser->screenshot('p508-card-1280');
        });
    }

    public function test_the_two_dates_stand_in_a_column_on_a_narrow_screen(): void
    {
        $this->priced();

        $this->browse(function (Browser $browser) {
            foreach ([[1280, 2], [375, 1]] as [$width, $columns]) {
                $this->viewport($browser, $width, 900);
                $browser->visit($this->url())->assertPresent('.calculator__dates');
                $m = $browser->script('const d = document.querySelector(".calculator__dates"); const l = [...d.querySelectorAll("label")].map(e => Math.round(e.getBoundingClientRect().top)); return [{rows: new Set(l).size, width: Math.round(d.getBoundingClientRect().width)}];')[0][0];
                fwrite(STDERR, "P-508 dates at {$width} px: {$m['rows']} row(s), block {$m['width']} px\n");
                $this->assertSame($columns === 2 ? 1 : 2, $m['rows'], $width.' px: '.($columns === 2 ? 'side by side' : 'a column'));
                $browser->screenshot("p508-dates-{$width}");
            }
        });
    }
}
