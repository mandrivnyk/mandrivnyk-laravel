<?php

namespace Tests\Browser;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;
use Tests\Feature\Sites\OneListOfWhatIsForSaleTest;

/**
 * P-536: the owner pressed «Взяти в оренду» with «Повернути» empty and landed in an empty cart.
 *
 * The build cannot answer this one. There are TWO forms on the page: the calculator holds the dates (both
 * `required`), and the one that posts to the cart holds the hidden copies. A browser checks the form it is
 * sending, so `required` on the dates was asking nobody - and only a real browser can show that the page now
 * stays where it is, that the message appears beside the empty field, and that the cursor goes there.
 *
 * What is NOT here, on purpose: the server's refusal and the cart's sentence. That path has no script in it and
 * is held by {@see OneListOfWhatIsForSaleTest}; this card does not touch it.
 */
class WithoutAReturnDateYouStayTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    /** A product with a tariff and no variants: the question of the card is the dates, nothing else. */
    private function tent(): void
    {
        Location::create(['code' => 'p536', 'name' => 'P536', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $product = $this->product('p536-tent', uk: 'Намет Tramp Lite Camp 4');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
    }

    /** Sets one date of the calculator the way a person does, events and all. */
    private function type(Browser $browser, string $name, string $value): void
    {
        $browser->script(<<<JS
            const el = document.querySelector('[data-calculator] input[name="{$name}"]');
            el.value = '{$value}';
            el.dispatchEvent(new Event('input', {bubbles: true}));
            el.dispatchEvent(new Event('change', {bubbles: true}));
        JS);
    }

    /** @return array{url: string, focus: string, invalid: string} where the browser stayed and what it points at */
    private function press(Browser $browser): array
    {
        // P-623: the solar page is longer, so the calculator's own button lands under the fixed bottom bar.
        $browser->clickClearOfTheBar('[data-cart-add] button')->pause(600);

        return [
            'url' => $browser->driver->getCurrentURL(),
            'focus' => (string) $browser->script('return (document.activeElement && document.activeElement.name) || "";')[0],
            'invalid' => (string) $browser->script(<<<'JS'
                const el = document.querySelector('[data-calculator] form :invalid');

                return el ? el.name : '';
            JS)[0],
        ];
    }

    public function test_an_empty_return_date_keeps_the_visitor_on_the_page_with_the_cursor_in_it(): void
    {
        $this->tent();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $browser->visit($this->origin().'/product/p536-tent/')->assertPresent('[data-cart-add] button');

            // «Отримати» is answered, «Повернути» is not - exactly the owner's walk of 28.10.
            $this->type($browser, 'from', '2031-03-04');
            $answer = $this->press($browser);
            $browser->screenshot('p536-return-empty-1280');

            $this->assertStringContainsString('/product/p536-tent/', $answer['url'], 'the page does not leave');
            $this->assertSame('to', $answer['invalid'], 'the browser points at «Повернути»');
            $this->assertSame('to', $answer['focus'], 'and the cursor stands in it');

            // The mirror: the date the visitor DID answer is still there, so nothing was cleared on the way.
            $this->assertSame('2031-03-04', (string) $browser->value('[data-calculator] input[name="from"]'));
        });
    }

    /**
     * The mirror of the one above, and it needs a word. «Отримати» is NEVER empty when the page loads: the
     * calculator fills it with the remembered day or the earliest pickup day, while «Повернути» is left empty on
     * purpose (`public/js/calculator.js:211-218`, the owner's decision in P-455) - which is exactly why the walk
     * of 28.10 ran into this. So an empty «Отримати» is reachable only by DELETING the date, and the test deletes
     * it instead of pretending the page hands it over empty.
     */
    public function test_a_receiving_date_the_visitor_deleted_stays_the_same_way(): void
    {
        $this->tent();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $browser->visit($this->origin().'/product/p536-tent/')->assertPresent('[data-cart-add] button');
            $browser->pause(500);
            $this->assertNotSame('', (string) $browser->value('[data-calculator] input[name="from"]'), 'the page fills the pickup day itself (P-455)');

            $this->type($browser, 'from', '');
            $this->type($browser, 'to', '2031-03-07');
            $answer = $this->press($browser);
            $browser->screenshot('p536-receive-empty-1280');

            $this->assertStringContainsString('/product/p536-tent/', $answer['url'], 'the page does not leave');
            $this->assertSame('from', $answer['invalid'], 'the browser points at «Отримати»');
            $this->assertSame('from', $answer['focus']);
        });
    }

    /** And with both answered the cart takes it, which is the half that must NOT have changed. */
    public function test_with_both_dates_the_cart_takes_the_line_as_it_did(): void
    {
        $this->tent();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $browser->visit($this->origin().'/product/p536-tent/');

            $this->type($browser, 'from', '2031-03-04');
            $this->type($browser, 'to', '2031-03-07');
            $browser->pause(700)->addToTheCart()->visit($this->origin().'/cart/');
            $browser->screenshot('p536-cart-1280');

            $browser->assertPresent('.cart__line')->assertDontSee('Перевірте дати й кількість');
        });
    }
}
