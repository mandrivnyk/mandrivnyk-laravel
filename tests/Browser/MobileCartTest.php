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

            // P-606: the number is now changed WITHOUT the page being drawn again, so «the field says 3» no
            // longer proves the server kept 3. The page is asked for afresh, and it answers from the session.
            $browser->script("const b = document.querySelectorAll('.cart__stepper-step'); b[1].click(); b[1].click();");
            $browser->pause(2000)->visit($this->origin().'/cart/')->assertPresent('.cart__stepper');
            $this->assertSame('3', $browser->driver->executeScript(self::READ)[0]['quantity'], 'the quantity the stepper showed was never kept');
        });
    }

    /**
     * P-606: the change happens where the visitor is looking. The page is not drawn again - and the only honest
     * way to say that is to leave something in THIS document and find it afterwards: a window property and a
     * data attribute both die in a reload, and no amount of «it looked instant» does.
     *
     * Three taps are one request, which is counted by taking `fetch` over; and while that one request is in the
     * air the line wears its working class, which is caught by an observer rather than by a lucky pause.
     */
    public function test_the_quantity_changes_without_the_page_being_drawn_again(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/cart/')->assertPresent('.cart__stepper');

            $before = $browser->driver->executeScript(self::READ)[0];
            // The header's cart counts LINES, so its number does not move when a line holds four things - its sum
            // does (CartSummary). What is asked of it is therefore that it changed, not what it changed to.
            $linkBefore = $browser->driver->executeScript("const n = document.querySelector('[data-cart-link]'); return [n ? n.textContent.replace(/\\s+/g, ' ').trim() : null];")[0];
            $browser->script(<<<'JS'
                window.__p606 = {alive: true, working: false, requests: 0};
                document.documentElement.dataset.p606 = 'the same document';
                const line = document.querySelector('.cart__line');
                new MutationObserver(() => {
                    if (line.classList.contains('cart__line--working')) { window.__p606.working = true; }
                }).observe(line, {attributes: true, attributeFilter: ['class']});
                const sent = window.fetch;
                window.fetch = function () { window.__p606.requests += 1; return sent.apply(this, arguments); };
            JS);

            $browser->script("const b = document.querySelectorAll('.cart__stepper-step'); b[1].click(); b[1].click(); b[1].click();");
            $browser->pause(2500);

            $m = $browser->driver->executeScript(<<<'JS'
                const text = (s) => { const n = document.querySelector(s); return n ? n.textContent.replace(/\s+/g, ' ').trim() : null; };
                return [{
                    mark: window.__p606 || null,
                    attribute: document.documentElement.dataset.p606 || null,
                    scrolled: Math.round(window.scrollY),
                    quantity: document.querySelector('[data-cart-quantity] input[name="quantity"]').value,
                    count: document.querySelector('.cart__stepper-count').textContent.trim(),
                    rent: text('.cart__rent'),
                    total: text('.cart__rent-total'),
                    deposit: text('.cart__strip-deposit'),
                    link: text('[data-cart-link]'),
                    working: document.querySelector('.cart__line').classList.contains('cart__line--working'),
                }];
            JS)[0];
            fwrite(STDERR, "\nP-606 three taps: ".json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p606-cart-375-four');

            // The page was never drawn again: what was put in this document is still in it.
            $this->assertNotNull($m['mark'], 'the window was emptied: the page WAS drawn again');
            $this->assertSame('the same document', $m['attribute'], 'the document was replaced');
            $this->assertSame(1, $m['mark']['requests'], 'three taps did not become one request');
            $this->assertTrue($m['mark']['working'], 'nothing said the request was in the air');
            $this->assertFalse($m['working'], 'the line is still dimmed after the answer came');

            // And the numbers are the server's, in place.
            $this->assertSame('4', $m['quantity']);
            $this->assertSame('4', $m['count']);
            $this->assertNotSame($before['rent'], $m['rent'], 'the line still says the sum of one thing');
            $this->assertNotSame($before['total'], $m['total'], 'the rent total did not follow');
            $this->assertNotNull($m['deposit'], 'the deposit strip was lost in the exchange');
            $this->assertNotNull($m['link'], 'the header lost its cart');
            $this->assertNotSame($linkBefore, $m['link'], 'the cart of the header still says the sum of one thing');
        });
    }

    /** P-606: a refusal puts the number back, and says so - a line that looks changed and is not is the worst answer here. */
    public function test_a_refused_quantity_puts_the_number_back_and_says_so(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/cart/')->assertPresent('.cart__stepper');

            // The field is made to carry something the server will not take. Nothing on the screen can do this:
            // the stepper only ever sends a whole number from one, which is the point of it.
            $browser->script(<<<'JS'
                var t = document.querySelector('.cart-toast'); if (t) { t.classList.remove('is-visible'); }
                document.querySelector('[data-cart-quantity] input[name="quantity"]').value = '0';
                document.querySelectorAll('.cart__stepper-step')[1].click();
                document.querySelector('[data-cart-quantity] input[name="quantity"]').value = 'сім';
            JS);
            $browser->waitFor('.cart-toast.is-visible', 10);

            $m = $browser->driver->executeScript(<<<'JS'
                return [{
                    toast: document.querySelector('.cart-toast').textContent.trim(),
                    bad: document.querySelector('.cart-toast').classList.contains('cart-toast--bad'),
                    quantity: document.querySelector('[data-cart-quantity] input[name="quantity"]').value,
                    count: document.querySelector('.cart__stepper-count').textContent.trim(),
                    line: document.querySelectorAll('.cart__line').length,
                    working: document.querySelector('.cart__line').classList.contains('cart__line--working'),
                }];
            JS)[0];
            fwrite(STDERR, 'P-606 refused: '.json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p606-cart-375-refused');

            $this->assertTrue($m['bad'], 'the refusal was shown as good news');
            $this->assertSame('Перевірте кількість.', $m['toast'], 'the script says something of its own instead of the page\'s sentence');
            $this->assertSame('1', $m['quantity'], 'the number stayed at what the server refused');
            $this->assertSame('1', $m['count']);
            $this->assertSame(1, $m['line'], 'the line was lost');
            $this->assertFalse($m['working'], 'the line is dimmed for ever after a refusal');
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

    /**
     * P-607: the line of the cart reads as a card - the tick beside the photo, the removal at the right end
     * of that same row, «Кількість:» and the stepper on one line, and a rule between the cards.
     *
     * The numbers are rectangles, because that is the only way to say «beside» and «does not run under»: a
     * removal placed at the top right of the card overlaps the name as soon as the name is long enough, and
     * the eye at one screen width is the worst instrument there is for noticing it.
     */
    public function test_on_a_phone_a_cart_line_reads_as_one_card(): void
    {
        $this->priced('p601-tent', 'Прокат двомісного намету Terra Incognita Alfa 2+1');
        $this->priced('p607-bag', 'Прокат спальника Pinguin Comfort');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/product/p607-bag/')->assertPresent('[data-calculator]');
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

            $browser->visit($this->origin().'/cart/')->assertPresent('.cart__line');
            $m = $browser->driver->executeScript(<<<'JS'
                const box = (el) => { const r = el.getBoundingClientRect(); return {top: Math.round(r.top), bottom: Math.round(r.bottom), left: Math.round(r.left), right: Math.round(r.right)}; };
                const line = document.querySelector('.cart__line');
                const tick = line.querySelector('.cart__tick');
                const name = line.querySelector('.cart__name');
                const remove = line.querySelector('.cart__remove');
                const quantity = line.querySelector('.cart__quantity').closest('td');
                const stepper = line.querySelector('.cart__stepper');
                const label = getComputedStyle(quantity, '::before');
                return [{
                    tick: box(tick), name: box(name), remove: box(remove),
                    quantityRow: box(quantity), stepper: box(stepper),
                    labelShown: label.content !== 'none' && label.content !== '',
                    rules: [...document.querySelectorAll('.cart__line')].map(l => getComputedStyle(l).borderBottomWidth),
                    aboveTheFirst: getComputedStyle(document.querySelector('.cart__lines')).borderTopWidth,
                    scroll: document.documentElement.scrollWidth,
                    inner: window.innerWidth,
                }];
            JS)[0];
            fwrite(STDERR, "\nP-607 cart line at 375 px: ".json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p607-cart-375');

            // One row: the tick, the name beside it, the removal at the right end of the same row.
            $this->assertLessThan($m['name']['left'], $m['tick']['right'], 'the tick is not to the left of the name');
            $this->assertLessThan($m['tick']['bottom'], $m['name']['top'], 'the tick stands on a row of its own above the name');
            $this->assertLessThan($m['name']['bottom'], $m['remove']['top'], 'the removal is not in the row of the name');
            $this->assertLessThanOrEqual($m['remove']['left'], $m['name']['right'], 'the name runs under «Видалити»');
            $this->assertGreaterThanOrEqual(44, $m['remove']['bottom'] - $m['remove']['top'], 'the removal is too small to hit');

            // «Кількість:» and the stepper share one row.
            $this->assertTrue($m['labelShown'], 'the quantity has lost its label');
            $this->assertLessThanOrEqual(8, abs($m['quantityRow']['top'] - $m['stepper']['top']), 'the label of the quantity stands on a row of its own above the stepper');

            // A rule under every card, and one above the first, so the set begins at the heading.
            $this->assertSame(['1px', '1px'], $m['rules'], 'the cards are not divided by a rule');
            $this->assertSame('1px', $m['aboveTheFirst'], 'the set does not begin with a rule under the heading');
            $this->assertLessThanOrEqual($m['inner'], $m['scroll'], 'the page slides sideways');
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
