<?php

namespace Tests\Browser;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-569: legacy's rules of the two date fields (prokat-v2.js:273, :290, :297, :499), in a real Chrome.
 *
 * The owner chose 30.10 for the pickup and 24.10 for the return, pressed «Взяти в оренду» and landed in an empty cart. Here:
 * the return's `min` follows the pickup; a return before it is invalid with legacy's sentence; the button is disabled while
 * the pair is wrong; and a submit that gets round the button anyway (`requestSubmit`, as Enter in a field would) stays on the
 * page. 2031-03-17 is a Monday, 03-19 a Wednesday, 03-24 a Monday.
 */
class TheReturnCannotPrecedeThePickupTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const SENTENCE = 'Дата повернення не може бути раніше дати отримання.';

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    private function tent(): void
    {
        Location::create(['code' => 'p569', 'name' => 'P569', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $product = $this->product('p569-tent', uk: 'Намет Tramp Lite Camp 4');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
    }

    private function type(Browser $browser, string $name, string $value): void
    {
        $browser->script(<<<JS
            const el = document.querySelector('[data-calculator] input[name="{$name}"]');
            el.value = '{$value}';
            el.dispatchEvent(new Event('input', {bubbles: true}));
            el.dispatchEvent(new Event('change', {bubbles: true}));
        JS);
    }

    private function js(Browser $browser, string $expression): mixed
    {
        return $browser->script('return '.$expression.';')[0];
    }

    public function test_the_return_field_follows_the_pickup_and_a_return_before_it_is_refused_in_legacys_words(): void
    {
        $this->tent();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $browser->visit($this->origin().'/product/p569-tent/')->assertPresent('[data-cart-add] button')->pause(500);

            $earliest = $this->js($browser, 'document.querySelector("[data-calculator]").dataset.earliest');
            $this->assertSame($earliest, $this->js($browser, 'document.querySelector("[data-calculator] input[name=from]").min'), 'the pickup cannot be in the past');
            $this->assertSame($earliest, $this->js($browser, 'document.querySelector("[data-calculator] input[name=to]").min'));

            $this->type($browser, 'from', '2031-03-19');
            $this->assertSame('2031-03-19', $this->js($browser, 'document.querySelector("[data-calculator] input[name=to]").min'), 'the return follows the pickup');

            $this->type($browser, 'to', '2031-03-17');
            $browser->pause(300);
            $this->assertFalse($this->js($browser, 'document.querySelector("[data-calculator] input[name=to]").validity.valid'));
            $this->assertSame(self::SENTENCE, $this->js($browser, 'document.querySelector("[data-calculator] input[name=to]").validationMessage'));
            $this->assertSame(self::SENTENCE, trim((string) $browser->text('[data-calculator-note]')), 'the sentence is on the page, the disabled button cannot say it');
            $browser->screenshot('p569-wrong-pair-1280');

            // Mending the return clears the refusal.
            $this->type($browser, 'to', '2031-03-24');
            $browser->pause(300);
            $this->assertTrue($this->js($browser, 'document.querySelector("[data-calculator] input[name=to]").validity.valid'));

            // Moving the pickup past a return that was fine: the old return is refused again.
            $this->type($browser, 'from', '2031-03-31');
            $this->assertFalse($this->js($browser, 'document.querySelector("[data-calculator] input[name=to]").validity.valid'));
        });
    }

    public function test_the_button_is_disabled_while_the_pair_is_wrong_and_comes_back_when_it_is_mended(): void
    {
        $this->tent();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $browser->visit($this->origin().'/product/p569-tent/')->assertPresent('[data-cart-add] button')->pause(500);

            $this->type($browser, 'from', '2031-03-19');
            $this->type($browser, 'to', '2031-03-17');
            $browser->pause(300);
            $this->assertTrue($this->js($browser, 'document.querySelector("[data-cart-add] button").disabled'), 'the button waits while the pair is wrong');
            // P-569: and it LOOKS as if it waits. Before this card nothing on the storefront was ever disabled, so the sheet
            // had no rule for it: the button stood full green and took presses that did nothing.
            $this->assertSame('0.5', $this->js($browser, 'getComputedStyle(document.querySelector("[data-cart-add] button")).opacity'), 'a waiting button is dimmed');
            $browser->screenshot('p569-button-disabled-1280');

            $this->type($browser, 'to', '2031-03-24');
            $browser->pause(900);
            $this->assertFalse($this->js($browser, 'document.querySelector("[data-cart-add] button").disabled'), 'and returns once the pair is right');
            $this->assertSame('1', $this->js($browser, 'getComputedStyle(document.querySelector("[data-cart-add] button")).opacity'), 'and is full again');
        });
    }

    public function test_pressing_with_a_wrong_pair_leads_nowhere(): void
    {
        $this->tent();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $browser->visit($this->origin().'/product/p569-tent/')->assertPresent('[data-cart-add] button')->pause(500);

            $this->type($browser, 'from', '2031-03-19');
            $this->type($browser, 'to', '2031-03-17');
            $browser->pause(300);

            // The real click on a disabled button, then a submit that goes round it (Enter in a field does that).
            $browser->clickClearOfTheBar('[data-cart-add] button')->pause(400);
            $this->js($browser, 'document.querySelector("[data-cart-add]").requestSubmit()');
            $browser->pause(800);

            $this->assertStringContainsString('/product/p569-tent/', $browser->driver->getCurrentURL(), 'the address is the same');
            $this->assertStringNotContainsString('/cart/', $browser->driver->getCurrentURL());
            $this->assertSame('to', $this->js($browser, '(document.activeElement && document.activeElement.name) || ""'), 'the cursor stands in the return field');
        });
    }
}
