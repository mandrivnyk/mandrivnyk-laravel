<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-601 / ADR 0040: the cart on a phone - no sideways scroll, a stepper for the quantity, quiet secondary
 * actions and ONE filled call to action.
 *
 * What only a browser answers: whether 375 px of screen hold the line (the table was `overflow-x: auto`, which
 * is the scroll the owner named), whether the stepper the script builds really changes the number and the sum,
 * and whether the page without that script still has the field and the button it always had (ADR 0033). The
 * desktop's five columns are measured next door, by {@see CartIsFiveColumnsTest}, and are not this card's.
 */
class MobileCartTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    private function priced(string $slug, string $name): void
    {
        $product = $this->product($slug, uk: $name);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 7600, 'is_available' => true, 'sort' => 0]);
    }

    /**
     * A rental line in the cart, the way a visitor makes one: the dates of the calculator and the button.
     *
     * Dusk keeps ONE browser for the class, and with it one cookie: without this the second test would start
     * with the first test's cart and add the same thing again, which the cart merges into one line of two.
     */
    private function fill(Browser $browser): void
    {
        $browser->visit($this->origin().'/cart/');
        $browser->driver->manage()->deleteAllCookies();
        $browser->visit($this->origin().'/product/p601-tent/')->assertPresent('[data-calculator]');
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
    }

    private const READ = <<<'JS'
        const money = (node) => node ? node.textContent.replace(/\s+/g, ' ').trim() : null;
        const field = document.querySelector('[data-cart-quantity] input[name="quantity"]');
        const update = document.querySelector('[data-cart-quantity] button[type="submit"]');
        const stepper = document.querySelector('.cart__stepper');
        const remove = document.querySelector('.cart__remove');
        // Every action on the screen, and whether it is FILLED: ADR 0040 allows exactly one.
        const filled = [...document.querySelectorAll('main button, main .cart__checkout a')]
            .filter(el => el.checkVisibility())
            .map(el => getComputedStyle(el).backgroundColor)
            .filter(colour => colour !== 'rgba(0, 0, 0, 0)' && colour !== 'transparent');
        return [{
            scroll: document.documentElement.scrollWidth,
            inner: window.innerWidth,
            tableScroll: document.querySelector('.cart__lines').scrollWidth,
            tableWidth: Math.round(document.querySelector('.cart__lines').getBoundingClientRect().width),
            headings: [...document.querySelectorAll('main h2')].map(h => h.textContent.trim()),
            quantity: field ? field.value : null,
            fieldSeen: field ? field.checkVisibility() : false,
            updateSeen: update ? update.checkVisibility() : false,
            stepperSeen: stepper ? stepper.checkVisibility() : false,
            stepperCount: stepper ? stepper.querySelector('.cart__stepper-count').textContent.trim() : null,
            removeSeen: remove ? remove.checkVisibility() : false,
            removeBackground: remove ? getComputedStyle(remove).backgroundColor : null,
            removeRight: remove ? Math.round(remove.getBoundingClientRect().right) : null,
            filled: filled.length,
            rent: money(document.querySelector('.cart__rent')),
            total: money(document.querySelector('.cart__rent-total')),
            days: money(document.querySelector('.cart__facts dd')),
        }];
    JS;

    public function test_on_a_phone_the_cart_reads_without_a_sideways_scroll_and_its_actions_are_quiet(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/cart/')->assertPresent('.cart__line');

            $m = $browser->driver->executeScript(self::READ)[0];
            fwrite(STDERR, "\nP-601 cart at 375 px: ".json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p601-cart-375');

            $this->assertLessThanOrEqual($m['inner'], $m['scroll'], 'the page slides sideways');
            $this->assertLessThanOrEqual($m['tableWidth'], $m['tableScroll'], 'the lines still scroll inside their own box: that is the scroll the owner named');
            $this->assertLessThanOrEqual($m['inner'], $m['removeRight'], '«Видалити» stands off the right edge, as it did before this card');

            // ADR 0040: the secondary action is quiet, and only the way on is filled.
            $this->assertTrue($m['removeSeen'], '«Видалити» is not on the screen at all');
            $this->assertSame('rgba(0, 0, 0, 0)', $m['removeBackground'], '«Видалити» is still a filled button');
            $this->assertSame(1, $m['filled'], 'more than one filled action on one screen: ADR 0040 allows the way on and nothing else');

            // Both halves of the cart are named, so neither reads as the whole of it.
            $this->assertSame(['Оренда'], $m['headings'], 'the rental half is not named');

            // The content P-493 put in the item's own cell is still there.
            $this->assertNotNull($m['days'], 'the billed days left the line');
            $this->assertNotNull($m['rent']);
            $this->assertNotNull($m['total']);
        });
    }

    public function test_the_stepper_changes_the_quantity_and_the_sum_follows_from_the_server(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/cart/')->assertPresent('.cart__stepper');

            $before = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame('1', $before['stepperCount']);
            $this->assertTrue($before['stepperSeen'], 'the script did not build the stepper');
            $this->assertFalse($before['fieldSeen'], 'the field and the stepper are both on the screen: one control, not two');
            $this->assertFalse($before['updateSeen']);

            // Two taps, one request: the script gathers them and the server draws the page again. The taps are
            // made in ONE script and not by two `click()` calls - WebDriver's own click takes a few hundred
            // milliseconds to find and scroll to the element, which is longer than the wait being measured.
            $browser->script("const b = document.querySelectorAll('.cart__stepper-step'); b[1].click(); b[1].click();");
            $browser->pause(2500)->assertPresent('.cart__line');
            $after = $browser->driver->executeScript(self::READ)[0];
            fwrite(STDERR, "P-601 after two taps: quantity {$after['quantity']}, line {$after['rent']}, total {$after['total']}\n");
            $browser->screenshot('p601-cart-375-three');

            $this->assertSame('3', $after['quantity'], 'the quantity the server kept is not the one the stepper showed');
            $this->assertNotSame($before['rent'], $after['rent'], 'the line still says the sum of one thing');
            $this->assertNotSame($before['total'], $after['total']);

            // And «−» at one does nothing, because a line is at least one thing - the same guard the server has.
            $browser->script("const b = document.querySelectorAll('.cart__stepper-step'); b[0].click(); b[0].click(); b[0].click();");
            $browser->pause(2500);
            $one = $browser->driver->executeScript(self::READ)[0];
            $this->assertSame('1', $one['quantity'], 'the stepper went below one');
        });
    }

    /** ADR 0033: the page is served working, and the stepper is what a script ADDS to it. */
    /**
     * P-603: the ticks. What only a browser answers is that «вибрати все» appears at all (the script builds
     * it), that unticking one line redraws the page with the sums of the rest, and that the way on is
     * barred when nothing is ticked.
     */
    public function test_the_ticks_choose_what_the_next_order_takes(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');
        $this->priced('p603-bag', 'Прокат спальника Pinguin Comfort');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/product/p603-bag/')->assertPresent('[data-calculator]');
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

            $browser->visit($this->origin().'/cart/')->assertPresent('.cart__tick-all');
            $read = <<<'JS'
                const ticks = [...document.querySelectorAll('.cart__tick')];
                const all = document.querySelector('.cart__tick-all');
                const button = document.querySelector('[data-cart-checkout]');
                return [{
                    ticks: ticks.length,
                    on: ticks.filter(t => t.checked).length,
                    allWords: all ? all.textContent.trim() : null,
                    takes: (document.querySelector('[data-cart-takes]') || {}).textContent || null,
                    disabled: button ? button.disabled : null,
                    total: (document.querySelector('.cart__rent-total') || {}).textContent.replace(/\s+/g, ' ').trim(),
                }];
            JS;

            $before = $browser->driver->executeScript($read)[0];
            $this->assertSame(2, $before['ticks'], 'two lines, two ticks');
            $this->assertSame(2, $before['on'], 'a line nobody unticked is ticked');
            $this->assertSame('(2)', trim((string) $before['takes']));
            $this->assertFalse($before['disabled']);
            $browser->screenshot('p603-cart-375');

            // One tick off: the script sends the choice and the page comes back with the other line's sums.
            $browser->script("document.querySelectorAll('.cart__tick')[0].click();");
            $browser->pause(2500)->assertPresent('.cart__tick-all');
            $after = $browser->driver->executeScript($read)[0];

            $this->assertSame(1, $after['on'], 'the tick did not stay off across the redraw');
            $this->assertSame('(1)', trim((string) $after['takes']));
            $this->assertNotSame($before['total'], $after['total'], 'the rent total still counts the unticked line');
            $browser->screenshot('p603-cart-375-one');

            // Nothing ticked: there is nothing to order, and the way on says so instead of leading nowhere.
            $browser->script("document.querySelectorAll('.cart__tick').forEach(t => { if (t.checked) { t.click(); } });");
            $browser->pause(2500);
            $none = $browser->driver->executeScript($read)[0];
            $this->assertSame(0, $none['on']);
            $this->assertTrue($none['disabled'], 'the way on is open with nothing ticked');
        });
    }

    /** P-604: the link that carries the set - printed by the server, with «Скопіювати» added by the script. */
    public function test_the_cart_can_be_shared_by_a_link(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/cart/')->assertPresent('[data-cart-share]');

            [[$seen, $link, $copy]] = $browser->script(<<<'JS'
                const box = document.querySelector('[data-cart-share]');
                const field = box.querySelector('[data-cart-share-link]');
                const copy = box.querySelector('.cart__share-copy');
                box.open = true;
                return [field.checkVisibility(), field.value, copy ? copy.textContent.trim() : null];
            JS);

            $this->assertTrue($seen, 'the link is not on the page');
            $this->assertStringContainsString('/cart/shared/', (string) $link);
            $this->assertSame('Скопіювати', $copy, 'the script did not add the copy button');
            $browser->screenshot('p604-share-375');

            // The link opens as a page of its own for a visitor who already has a cart: it asks first.
            $browser->visit((string) $link)->assertSee('Набір, яким з вами поділились')->assertSee('Додати до мого кошика');
            $browser->screenshot('p604-shared-375');
        });
    }

    public function test_without_the_script_the_field_and_its_button_are_what_they_always_were(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);

            $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                'cmd' => 'Network.enable', 'params' => (object) [],
            ]);
            $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                'cmd' => 'Network.setBlockedURLs', 'params' => ['urls' => ['*cart-quantity.js*']],
            ]);

            try {
                $browser->visit($this->origin().'/cart/')->assertPresent('.cart__line');
                $m = $browser->driver->executeScript(self::READ)[0];

                $this->assertFalse($m['stepperSeen'], 'the stepper is there without its script');
                $this->assertTrue($m['fieldSeen'], 'no script and no field either: the quantity cannot be changed at all');
                $this->assertTrue($m['updateSeen']);
                $this->assertLessThanOrEqual($m['inner'], $m['scroll'], 'and the page still does not slide sideways');

                $browser->type('[data-cart-quantity] input[name="quantity"]', '4')
                    ->pressClearOfTheBar('[data-cart-quantity] button[type="submit"]')
                    ->pause(1500);
                $after = $browser->driver->executeScript(self::READ)[0];
                $this->assertSame('4', $after['quantity'], 'the plain form no longer changes the quantity');
            } finally {
                $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                    'cmd' => 'Network.setBlockedURLs', 'params' => ['urls' => []],
                ]);
            }
        });
    }
}
