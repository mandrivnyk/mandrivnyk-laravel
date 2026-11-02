<?php

namespace Tests\Browser;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-605 / ADR 0040: the steps of the checkout on a phone, in the same quiet style as the cart (P-601).
 *
 * The flow is P-342's and is not this card's: what is measured here is what the eye meets on each step - ONE
 * filled action, a target a thumb can hit on everything that is pressed, and no page that stands sideways.
 * That the steps still refuse what they always refused is the business of the feature tests of the checkout.
 */
class MobileCheckoutTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The town the pickup belongs to: without a customer location the last step has nowhere to send the
        // request and answers «Не вдалося надіслати заявку» (measured 02.11, the first run of this test).
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $product = $this->product('p605-tent', uk: 'Прокат тримісного намету Alpine Lodge 3');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
    }

    /**
     * Everything a step asks to be pressed, and whether it is filled. A target smaller than 44 px is named with
     * its own text, so a failure says WHICH control is too small instead of «false is not true».
     */
    private const READ = <<<'JS'
        const pressable = [...document.querySelectorAll('main button, main .checkout__actions a, main .checkout__option, main .checkout__field input, main .checkout__field textarea')]
            .filter(el => el.checkVisibility());
        const small = pressable
            .map(el => ({what: (el.textContent || el.getAttribute('aria-label') || el.name || el.tagName).replace(/\s+/g, ' ').trim().slice(0, 40), height: Math.round(el.getBoundingClientRect().height)}))
            .filter(el => el.height < 44);
        const filled = [...document.querySelectorAll('main button, main .cart__checkout a')]
            .filter(el => el.checkVisibility())
            .map(el => getComputedStyle(el).backgroundColor)
            .filter(colour => colour !== 'rgba(0, 0, 0, 0)' && colour !== 'transparent');
        return [{
            scroll: document.documentElement.scrollWidth,
            inner: window.innerWidth,
            pressable: pressable.length,
            small: small,
            filled: filled.length,
            step: (document.querySelector('.checkout__step--current') || {}).textContent || null,
        }];
    JS;

    private function look(Browser $browser, string $where): void
    {
        $m = $browser->driver->executeScript(self::READ)[0];
        fwrite(STDERR, "\nP-605 {$where} at 375 px: ".json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);

        $this->assertLessThanOrEqual($m['inner'], $m['scroll'], "{$where}: the page slides sideways");
        $this->assertGreaterThan(0, $m['pressable'], "{$where}: nothing to press was found - the measurement is empty");
        $this->assertSame([], $m['small'], "{$where}: a control a thumb cannot hit");
        $this->assertSame(1, $m['filled'], "{$where}: the step has more than one filled action, or none");
        $browser->screenshot('p605-'.$where.'-375');
    }

    public function test_every_step_of_the_checkout_is_quiet_on_a_phone(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);

            $browser->visit($this->origin().'/cart/');
            $browser->driver->manage()->deleteAllCookies();
            $browser->visit($this->origin().'/product/p605-tent/')->assertPresent('[data-calculator]');
            $browser->script(<<<'JS'
                const set = (name, value) => {
                    const el = document.querySelector(`[data-calculator] input[name="${name}"]`);
                    el.value = value;
                    el.dispatchEvent(new Event('input', {bubbles: true}));
                    el.dispatchEvent(new Event('change', {bubbles: true}));
                };
                set('from', '2031-03-04');
                set('to', '2031-03-07');
            JS);
            $browser->pause(700)->addToTheCart();

            $browser->visit($this->origin().'/checkout/')->assertPresent('.checkout__form');
            $this->look($browser, 'contacts');

            $browser->type('#checkout-name', 'Орест Покупець')->type('#checkout-phone', '+38 (050) 123-45-67')
                ->pressClearOfTheBar('button[type=submit]')->waitForLocation('/checkout/delivery/');
            $this->look($browser, 'delivery');

            $browser->radio('method', 'pickup')
                ->pressClearOfTheBar('button[type=submit]')->waitForLocation('/checkout/confirm/');
            $this->look($browser, 'confirm');

            $browser->pressClearOfTheBar('.checkout__form button[type=submit]')->waitForLocation('/checkout/success/');
            $browser->screenshot('p605-success-375');
            $this->assertLessThanOrEqual(375, $browser->script('return document.documentElement.scrollWidth')[0], 'success: the page slides sideways');
        });
    }

    /** The desktop keeps its own layout: the card changes the style, not the shape of the step. */
    public function test_the_desktop_step_is_not_moved(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);

            $browser->visit($this->origin().'/cart/');
            $browser->driver->manage()->deleteAllCookies();
            $browser->visit($this->origin().'/product/p605-tent/')->assertPresent('[data-calculator]');
            $browser->script("document.querySelector('[data-calculator] [name=from]').value = '2031-07-12'; document.querySelector('[data-calculator] [name=to]').value = '2031-07-15';");
            $browser->pause(400)->addToTheCart();

            $browser->visit($this->origin().'/checkout/')->assertPresent('.checkout__form');
            [[$formWidth, $actions, $filled]] = $browser->script(<<<'JS'
                const form = document.querySelector('.checkout__form').getBoundingClientRect();
                const row = getComputedStyle(document.querySelector('.checkout__actions'));
                return [Math.round(form.width), row.justifyContent,
                    [...document.querySelectorAll('main button')].filter(b => getComputedStyle(b).backgroundColor !== 'rgba(0, 0, 0, 0)').length];
            JS);

            $this->assertSame(520, $formWidth, 'the form of the step is not the 520 px column it was');
            $this->assertSame('space-between', $actions, 'the way back and the way on no longer stand at the two ends');
            $this->assertSame(1, $filled, 'the desktop step has more than one filled action');
            $browser->screenshot('p605-contacts-1280');
        });
    }
}
