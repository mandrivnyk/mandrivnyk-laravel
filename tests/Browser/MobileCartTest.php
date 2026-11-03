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

    /** P-614: a product with NEW goods on the shelf - stock, so a visitor may want several. */
    private function shelved(string $slug, string $name, int $stock, int $price): int
    {
        $product = $this->product($slug, uk: $name);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => $price - 100, 'is_available' => true, 'sort' => 0]);

        return (int) CatalogueProductVariant::create([
            'catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => $price,
            'is_available' => true, 'stock' => $stock, 'sort' => 1, 'article' => 'A-'.$slug,
        ])->id;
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
        const filled = [...document.querySelectorAll('main button, main .mc-checkout a')]
            .filter(el => el.checkVisibility())
            .map(el => getComputedStyle(el).backgroundColor)
            .filter(colour => colour !== 'rgba(0, 0, 0, 0)' && colour !== 'transparent');
        return [{
            scroll: document.documentElement.scrollWidth,
            inner: window.innerWidth,
            // P-618: the cart is cards now, so what used to be the table's own sideways scroll is the card's.
            tableScroll: document.querySelector('.cart__line').scrollWidth,
            tableWidth: Math.round(document.querySelector('.cart__line').getBoundingClientRect().width),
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
            days: money(document.querySelector('.mc-days b')),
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
                    allOn: document.querySelector('.cart__tick-all input').checked,
                    allMixed: document.querySelector('.cart__tick-all input').indeterminate,
                    disabled: button ? button.disabled : null,
                    total: (document.querySelector('.cart__rent-total') || {}).textContent.replace(/\s+/g, ' ').trim(),
                }];
            JS;

            $before = $browser->driver->executeScript($read)[0];
            $this->assertSame(2, $before['ticks'], 'two lines, two ticks');
            $this->assertSame(2, $before['on'], 'a line nobody unticked is ticked');
            $this->assertSame('2', trim((string) $before['takes']));
            $this->assertFalse($before['disabled']);
            $browser->screenshot('p603-cart-375');

            // One tick off: the script sends the choice and the page comes back with the other line's sums.
            $browser->script("document.querySelectorAll('.cart__tick')[0].click();");
            $browser->pause(2500)->assertPresent('.cart__tick-all');
            $after = $browser->driver->executeScript($read)[0];

            $this->assertSame(1, $after['on'], 'the tick did not stay off across the redraw');
            $this->assertSame('1', trim((string) $after['takes']));
            // P-618: «Вибрати все» is a checkbox now and can show the third state a button could not -
            // some ticked, not all. That state is a PROPERTY, so it is read from the element, not the markup.
            $this->assertTrue($after['allMixed'], 'one of two ticked, and «Вибрати все» does not say «some»');
            $this->assertTrue($before['allOn'], 'everything ticked, and «Вибрати все» is not on');
            $this->assertFalse($before['allMixed']);
            $this->assertNotSame($before['total'], $after['total'], 'the rent total still counts the unticked line');
            $browser->screenshot('p603-cart-375-one');

            // Nothing ticked: there is nothing to order, and the way on says so instead of leading nowhere.
            $browser->script("document.querySelectorAll('.cart__tick').forEach(t => { if (t.checked) { t.click(); } });");
            $browser->pause(2500);
            $none = $browser->driver->executeScript($read)[0];
            $this->assertSame(0, $none['on']);
            $this->assertTrue($none['disabled'], 'the way on is open with nothing ticked');
            $this->assertFalse($none['allOn'], 'nothing ticked, and «Вибрати все» is still on');
            $this->assertFalse($none['allMixed']);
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
                // P-618: the price and the stepper share the card's own row now (`.mc-price-row`), and the
                // label beside them is the price itself rather than a `data-label` drawn by CSS.
                const quantity = line.querySelector('.mc-price-row');
                const stepper = line.querySelector('.cart__stepper');
                const label = {content: quantity.querySelector('b') ? '"' + quantity.querySelector('b').textContent.trim() + '"' : 'none'};
                return [{
                    tick: box(tick), name: box(name), remove: box(remove),
                    quantityRow: box(quantity), stepper: box(stepper),
                    labelShown: label.content !== 'none' && label.content !== '',
                    // P-618: every line is a bordered card of the owner's design, so the rule that divided
                    // them is the card's own edge - all four sides, not a line under each.
                    rules: [...document.querySelectorAll('.cart__line')].map(l => getComputedStyle(l).borderBottomWidth),
                    aboveTheFirst: getComputedStyle(document.querySelector('.cart__line')).borderTopWidth,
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

    /**
     * P-609: the wheel has a slot. Its appearing and disappearing must not move the stepper, and the row is
     * `space-between` (P-607), so anything that enters the flow on the right shoves the stepper left.
     *
     * The class is put on by hand rather than caught mid-request on purpose: the claim is about the SHEET,
     * not about timing, and a rectangle read during a race would prove it only on the runs where the race
     * went the right way. The real request is measured too, from inside the observer, so both readings have
     * to agree.
     */
    public function test_the_wheel_does_not_move_the_stepper(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/cart/')->assertPresent('.cart__stepper');

            $m = $browser->driver->executeScript(<<<'JS'
                const box = (s) => { const r = document.querySelector(s).getBoundingClientRect(); return {left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top)}; };
                const line = document.querySelector('.cart__line');
                const quiet = box('.cart__stepper');
                line.classList.add('cart__line--working');
                const busy = box('.cart__stepper');
                const wheel = box('.cart__spinner');
                const seen = getComputedStyle(document.querySelector('.cart__spinner')).visibility;
                line.classList.remove('cart__line--working');
                return [{quiet: quiet, busy: busy, wheel: wheel, seen: seen, hidden: getComputedStyle(document.querySelector('.cart__spinner')).visibility}];
            JS)[0];
            fwrite(STDERR, "\nP-609 stepper with and without the wheel: ".json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p609-cart-375-working');

            $this->assertSame($m['quiet'], $m['busy'], 'the wheel moved the stepper');
            $this->assertLessThanOrEqual($m['busy']['left'], $m['wheel']['right'], 'the wheel is not to the left of the stepper');
            $this->assertSame('visible', $m['seen'], 'the wheel is not shown while the request is in the air');
            $this->assertSame('hidden', $m['hidden'], 'the wheel stays on the screen after the answer');

            // And the same thing during a real request: the rectangle is read from inside the observer, so
            // it is the one that was true while the wheel was actually on the screen.
            $browser->script(<<<'JS'
                window.__p609 = null;
                const line = document.querySelector('.cart__line');
                new MutationObserver(() => {
                    if (line.classList.contains('cart__line--working') && window.__p609 === null) {
                        const r = document.querySelector('.cart__stepper').getBoundingClientRect();
                        window.__p609 = {left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top)};
                    }
                }).observe(line, {attributes: true, attributeFilter: ['class']});
                document.querySelectorAll('.cart__stepper-step')[1].click();
            JS);
            $browser->pause(2500);
            $flight = $browser->driver->executeScript('return [window.__p609];')[0];
            $this->assertNotNull($flight, 'the request never reported itself as in flight');
            $this->assertSame($m['quiet'], $flight, 'during a real request the stepper stood somewhere else');
        });
    }

    /** P-611: the share button wears a sign, drawn by this storefront's own means - a mask, as every other sign is (P-452). */
    public function test_the_share_button_wears_a_sign(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/cart/')->assertPresent('[data-cart-share]');

            $m = $browser->driver->executeScript(<<<'JS'
                const summary = document.querySelector('.cart__share > summary');
                const sign = getComputedStyle(summary, '::before');
                return [{
                    content: sign.content,
                    width: sign.width,
                    height: sign.height,
                    mask: (sign.maskImage || sign.webkitMaskImage || '').slice(0, 40),
                    colour: sign.backgroundColor,
                    words: summary.textContent.trim(),
                    files: [...document.querySelectorAll('img, svg')].filter(n => n.closest('.cart__share')).length,
                }];
            JS)[0];
            fwrite(STDERR, 'P-611 share sign: '.json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p611-share-375');

            $this->assertNotSame('none', $m['content'], 'the share button has no sign at all');
            $this->assertSame('18px', $m['width'], 'the sign is not the size the card asked for');
            $this->assertSame('18px', $m['height']);
            $this->assertStringContainsString('data:image/svg+xml', $m['mask'], 'the sign is a file or a font, not a drawing of ours');
            $this->assertSame('Поділитися кошиком', $m['words'], 'the words are no longer the label');
            $this->assertSame(0, $m['files'], 'something was added to the markup: the storefront draws its signs in the sheet');
        });
    }

    /**
     * P-612: «Видалити» takes the line out where it stands. The same proof as P-606's - something is left in
     * THIS document and found afterwards - because «it looked instant» says nothing about a reload.
     */
    public function test_a_line_is_removed_without_the_page_being_drawn_again(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');
        $this->priced('p612-bag', 'Прокат спальника Pinguin Comfort');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/product/p612-bag/')->assertPresent('[data-calculator]');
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
            $before = $browser->driver->executeScript(<<<'JS'
                return [{
                    lines: document.querySelectorAll('.cart__line').length,
                    total: document.querySelector('.cart__rent-total').textContent.replace(/\s+/g, ' ').trim(),
                    takes: document.querySelector('[data-cart-takes]').textContent.trim(),
                }];
            JS)[0];
            $this->assertSame(2, $before['lines']);
            $this->assertSame('2', $before['takes']);

            $browser->script("window.__p612 = 'the same document'; document.querySelectorAll('.cart__line .cart__remove')[0].click();");
            $browser->pause(2500);

            $m = $browser->driver->executeScript(<<<'JS'
                return [{
                    mark: window.__p612 || null,
                    lines: document.querySelectorAll('.cart__line').length,
                    names: [...document.querySelectorAll('.cart__name')].map(n => n.textContent.trim()),
                    total: document.querySelector('.cart__rent-total').textContent.replace(/\s+/g, ' ').trim(),
                    takes: document.querySelector('[data-cart-takes]').textContent.trim(),
                    disabled: document.querySelector('[data-cart-checkout]').disabled,
                    link: document.querySelector('[data-cart-link]').textContent.replace(/\s+/g, ' ').trim(),
                }];
            JS)[0];
            fwrite(STDERR, 'P-612 after one removal: '.json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p612-cart-375-one-gone');

            $this->assertSame('the same document', $m['mark'], 'the page WAS drawn again');
            $this->assertSame(1, $m['lines'], 'the row did not leave');
            $this->assertNotSame($before['total'], $m['total'], 'the rent total still counts the line that went');
            $this->assertSame('1', $m['takes'], 'the way on still counts the line that went');
            $this->assertFalse($m['disabled']);
            $this->assertStringContainsString('(1)', $m['link'], 'the header still counts the line that went');

            // And the server kept it: the page is asked for afresh.
            $browser->visit($this->origin().'/cart/');
            $kept = $browser->driver->executeScript("return [document.querySelectorAll('.cart__line').length];")[0];
            $this->assertSame(1, $kept, 'the line came back: the removal never reached the server');
        });
    }

    /** P-612: the last line out means the cart is empty, and the empty state is the page's, not the script's. */
    public function test_the_last_line_out_leaves_the_empty_cart(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/cart/')->assertPresent('.cart__line');

            $browser->script("document.querySelector('.cart__line .cart__remove').click();");
            $browser->waitFor('.cart__empty', 10)->assertMissing('.cart__line');
            $browser->screenshot('p612-cart-375-empty');

            $m = $browser->driver->executeScript("return [document.querySelector('.cart__empty').textContent.trim(), document.querySelectorAll('.cart__share, [data-cart-checkout]').length];")[0];
            $this->assertNotSame('', $m, 'the empty cart says nothing');
        });
    }

    /** P-612 / ADR 0033: with the script blocked, «Видалити» is the form it always was. */
    public function test_without_its_script_removal_posts_and_reloads(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');
        $this->priced('p612-bag', 'Прокат спальника Pinguin Comfort');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/product/p612-bag/')->assertPresent('[data-calculator]');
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

            $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                'cmd' => 'Network.enable', 'params' => (object) [],
            ]);
            $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                'cmd' => 'Network.setBlockedURLs', 'params' => ['urls' => ['*cart-remove.js*']],
            ]);

            try {
                $browser->visit($this->origin().'/cart/')->assertPresent('.cart__line');
                $browser->script("window.__p612 = 'the same document';");
                $browser->pressClearOfTheBar('.cart__line .cart__remove')->pause(2000);

                $m = $browser->driver->executeScript("return [{mark: window.__p612 || null, lines: document.querySelectorAll('.cart__line').length}];")[0];
                $this->assertNull($m['mark'], 'the page was NOT drawn again: the plain form no longer posts');
                $this->assertSame(1, $m['lines'], 'the plain form no longer removes the line');
            } finally {
                $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                    'cmd' => 'Network.setBlockedURLs', 'params' => ['urls' => []],
                ]);
            }
        });
    }

    /**
     * P-615: «Скопіювати» really copies - over plain http too, which is where the owner found it not copying.
     *
     * The proof is not the button's own word: the link is copied and then PASTED into another field with the
     * keyboard, so what is read back came out of the system clipboard. `navigator.clipboard` is given only to
     * a secure context and the dev site is http, so this is exactly the path that was silently doing nothing.
     */
    public function test_the_copy_button_really_copies(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/cart/')->assertPresent('[data-cart-share]');

            $link = $browser->driver->executeScript(<<<'JS'
                const box = document.querySelector('[data-cart-share]');
                box.open = true;
                // The field to paste into is pinned to the TOP of the window: at the foot of the page the
                // bottom bar (P-589) takes the click, which is what it is there for.
                const paste = document.createElement('input');
                paste.id = 'p615-paste';
                paste.type = 'text';
                paste.style.cssText = 'position:fixed;top:0;left:0;z-index:99999;width:200px';
                document.body.appendChild(paste);
                return [box.querySelector('[data-cart-share-link]').value];
            JS)[0];
            $this->assertStringContainsString('/cart/shared/', (string) $link);

            $browser->clickClearOfTheBar('.cart__share-copy')->pause(300);
            $said = $browser->driver->executeScript("return [document.querySelector('.cart__share-copy').textContent.trim()];")[0];

            $browser->click('#p615-paste')->keys('#p615-paste', ['{control}', 'v'])->pause(300);
            $pasted = $browser->driver->executeScript("return [document.querySelector('#p615-paste').value];")[0];
            fwrite(STDERR, "\nP-615 copy: button said «{$said}», clipboard held «{$pasted}»".PHP_EOL);
            $browser->screenshot('p615-copy-375');

            $this->assertSame($link, $pasted, 'the clipboard does not hold the link: the button only selected the text');
            $this->assertSame('Скопійовано', $said, 'the button did not say the copy had happened');
        });
    }

    /**
     * P-615: where the browser has a share sheet, the button opens it with the LINK and nothing else.
     *
     * `navigator.share` has to be in place before the page's own script runs - it asks once, at load, whether
     * the browser has one - so it is put there by CDP, on every new document, rather than afterwards.
     */
    public function test_where_the_browser_has_a_share_sheet_the_button_opens_it(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);

            $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                'cmd' => 'Page.addScriptToEvaluateOnNewDocument',
                'params' => ['source' => 'window.__p615 = null; navigator.share = function (data) { window.__p615 = data; return Promise.resolve(); };'],
            ]);

            try {
                $browser->visit($this->origin().'/cart/')->assertPresent('.cart__share-now');

                $m = $browser->driver->executeScript(<<<'JS'
                    const box = document.querySelector('[data-cart-share]');
                    box.open = true;
                    const now = document.querySelector('.cart__share-now');
                    return [{
                        words: now.textContent.trim(),
                        filled: getComputedStyle(now).backgroundColor,
                        tall: Math.round(now.getBoundingClientRect().height),
                        field: document.querySelector('[data-cart-share-link]').value,
                    }];
                JS)[0];

                $browser->clickClearOfTheBar('.cart__share-now')->pause(400);
                $shared = $browser->driver->executeScript('return [window.__p615];')[0];
                fwrite(STDERR, 'P-615 sheet: '.json_encode([$m, $shared], JSON_UNESCAPED_UNICODE).PHP_EOL);
                $browser->screenshot('p615-sheet-375');

                $this->assertNotNull($shared, 'the button did not open the sheet');
                $this->assertSame($m['field'], $shared['url'], 'the sheet was handed something other than the cart link');
                $this->assertStringContainsString('/cart/shared/', (string) $shared['url']);
                // P-604's privacy: ids, dates and quantities travel, nothing of the person does.
                $this->assertSame(['title', 'url'], array_keys($shared), 'something besides the title and the link was handed to the sheet');
                $this->assertSame('Надіслати', $m['words']);
                $this->assertSame('rgba(0, 0, 0, 0)', $m['filled'], 'the share button is filled: ADR 0040 allows one filled action, and it is the way on');
                $this->assertGreaterThanOrEqual(44, $m['tall'], 'the share button is too small to hit');

                // And the link stays on the page for whoever would rather paste it somewhere the sheet does not list.
                $browser->assertPresent('[data-cart-share-link]')->assertPresent('.cart__share-copy');
            } finally {
                $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
                    'cmd' => 'Page.removeScriptToEvaluateOnNewDocument', 'params' => ['identifier' => '1'],
                ]);
            }
        });
    }

    /**
     * P-614: a NEW thing to buy has a stepper with a ceiling; a used piece has one of itself and no stepper.
     *
     * What only a browser answers: that the stepper the script builds really stands on the purchase line, that
     * «+» stops dead at what is left in stock, and that the sum and «Разом купівля» come back from the server
     * without the page being drawn again - the same proof as P-606's, a mark left in THIS document.
     */
    public function test_a_new_thing_to_buy_has_a_stepper_and_a_ceiling(): void
    {
        $this->shelved('p614-stove', 'Пальник Kovea Supalite', stock: 3, price: 1000);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit($this->origin().'/cart/');
            $browser->driver->manage()->deleteAllCookies();

            // Both halves of the shelf: the new one and the used piece beside it.
            $browser->visit($this->origin().'/product/p614-stove/')->assertPresent('.sale-offers');
            $browser->script("document.querySelectorAll('.sale-offers input[name=\"variant\"]')[1].checked = true;");
            $browser->pressClearOfTheBar('.sale-offers button[type=submit]')->pause(800);
            $browser->visit($this->origin().'/product/p614-stove/')->assertPresent('.sale-offers');
            $browser->script("document.querySelectorAll('.sale-offers input[name=\"variant\"]')[0].checked = true;");
            $browser->pressClearOfTheBar('.sale-offers button[type=submit]')->pause(800);

            $browser->visit($this->origin().'/cart/')->assertPresent('.cart__sale-line');
            $before = $browser->driver->executeScript(<<<'JS'
                const rows = [...document.querySelectorAll('.cart__sale-line')].map(r => ({
                    name: r.querySelector('.cart__name') ? r.querySelector('.cart__name').textContent.trim().slice(0, 30) : null,
                    stepper: !!r.querySelector('.cart__stepper'),
                    limit: r.querySelector('[data-cart-quantity]') ? r.querySelector('[data-cart-quantity]').dataset.limit : null,
                    count: r.querySelector('.cart__stepper-count') ? r.querySelector('.cart__stepper-count').textContent.trim() : r.querySelector('.cart__one').textContent.trim(),
                    sum: r.querySelector('.cart__sale-sum').textContent.replace(/\s+/g, ' ').trim(),
                }));
                return [{rows: rows, total: document.querySelector('.cart__sale-total').textContent.replace(/\s+/g, ' ').trim()}];
            JS)[0];
            fwrite(STDERR, "\nP-614 purchase lines: ".json_encode($before, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p614-sale-375');

            $this->assertCount(2, $before['rows'], 'the new thing and the used piece');
            $withStepper = array_values(array_filter($before['rows'], fn ($row) => $row['stepper']));
            $this->assertCount(1, $withStepper, 'exactly one line has a stepper: the used piece is one of itself');
            $this->assertSame('3', $withStepper[0]['limit'], 'the stepper does not carry the stock as its ceiling');
            $this->assertSame('1', $withStepper[0]['count']);

            // The mark that says the page was never drawn again, and the ceiling that says «+» stops.
            $browser->script(<<<'JS'
                window.__p614 = 'the same document';
                const more = document.querySelectorAll('.cart__sale-line .cart__stepper-step')[1];
                more.click(); more.click(); more.click(); more.click();
            JS);
            $browser->pause(2500);

            $m = $browser->driver->executeScript(<<<'JS'
                const row = document.querySelector('.cart__sale-line [data-cart-quantity]').closest('.mc-item');
                return [{
                    mark: window.__p614 || null,
                    quantity: row.querySelector('input[name="quantity"]').value,
                    count: row.querySelector('.cart__stepper-count').textContent.trim(),
                    moreOff: document.querySelectorAll('.cart__sale-line .cart__stepper-step')[1].disabled,
                    sum: row.querySelector('.cart__sale-sum').textContent.replace(/\s+/g, ' ').trim(),
                    total: document.querySelector('.cart__sale-total').textContent.replace(/\s+/g, ' ').trim(),
                }];
            JS)[0];
            fwrite(STDERR, 'P-614 after four taps on «+»: '.json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p614-sale-375-three');

            $this->assertSame('the same document', $m['mark'], 'the page WAS drawn again');
            $this->assertSame('3', $m['quantity'], 'four taps on «+» went past the three there are');
            $this->assertSame('3', $m['count']);
            $this->assertTrue($m['moreOff'], '«+» is still pressable at the ceiling');
            $this->assertStringContainsString('3 000', $m['sum'], 'the sum of the line is not price times quantity');
            $this->assertNotSame($before['total'], $m['total'], '«Разом купівля» did not follow');

            // And the server kept it: the page is asked for afresh.
            $browser->visit($this->origin().'/cart/');
            $kept = $browser->driver->executeScript("return [document.querySelector('.cart__sale-line input[name=\"quantity\"]').value];")[0];
            $this->assertSame('3', $kept, 'the quantity the stepper showed was never kept');
        });
    }

    /**
     * P-616: the bar's count and sum stop running together - «4 21 950 грн» read three ways, and the owner
     * said so on 03.11.
     *
     * The brackets are CSS, and this test is mostly about that: the sum's text is what the script REWRITES
     * after every change (P-593, P-606, P-612), so a bracket typed into that string would last until the first
     * «+». So the brackets are read back after a change of quantity AND after a removal, and the empty cart is
     * asked whether it is wearing a pair around nothing.
     */
    public function test_the_bars_count_and_sum_do_not_run_together(): void
    {
        $this->priced('p601-tent', 'Прокат тримісного намету Alpine Lodge 3');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->fill($browser);
            $browser->visit($this->origin().'/cart/')->assertPresent('.cart__stepper');

            $read = <<<'JS'
                const cell = document.querySelector('[data-bar-node="cart"]');
                const sum = cell.querySelector('[data-bar-sum]');
                const count = cell.querySelector('[data-bar-count]');
                const before = getComputedStyle(sum, '::before').content;
                const after = getComputedStyle(sum, '::after').content;
                return [{
                    count: count.textContent.trim(),
                    label: count.getAttribute('aria-label'),
                    sum: sum.textContent.trim(),
                    open: before,
                    close: after,
                    // `innerText` leaves CSS-drawn content out, so it is NOT where the brackets are read from -
                    // it is here only to show what the rest of the cell says. The brackets are the computed
                    // `::before`/`::after` above, and the screenshot beside this run.
                    seen: cell.innerText.replace(/\s+/g, ' ').trim(),
                    // That they take room, and are not drawn into nothing: the sum's box against its own text.
                    wide: Math.round(sum.getBoundingClientRect().width),
                    textWide: Math.round(((r) => { const s = document.createElement('span'); s.style.cssText = 'position:absolute;visibility:hidden;white-space:nowrap;font:' + getComputedStyle(sum).font; s.textContent = sum.textContent; document.body.appendChild(s); const w = s.getBoundingClientRect().width; s.remove(); return w; })()),
                }];
            JS;

            $one = $browser->driver->executeScript($read)[0];
            fwrite(STDERR, "\nP-616 bar with one line: ".json_encode($one, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p616-bar-375');

            $this->assertSame('"("', $one['open'], 'the sum of the bar wears no opening bracket');
            $this->assertSame('")"', $one['close']);
            $this->assertNotSame('', $one['sum']);
            $this->assertGreaterThan($one['textWide'], $one['wide'], 'the brackets take no room: they are drawn into nothing');
            $this->assertNotSame('', trim((string) $one['label']), 'the count lost its spoken label');

            // The script rewrites the sum: the brackets have to be there afterwards too.
            $browser->script("const b = document.querySelectorAll('.cart__stepper-step'); b[1].click(); b[1].click();");
            $browser->pause(2500);
            $three = $browser->driver->executeScript($read)[0];
            fwrite(STDERR, 'P-616 bar after the quantity changed: '.json_encode($three, JSON_UNESCAPED_UNICODE).PHP_EOL);

            $this->assertSame('"("', $three['open'], 'the brackets did not survive the script rewriting the sum');
            $this->assertSame('")"', $three['close']);
            $this->assertNotSame($one['sum'], $three['sum'], 'the sum of the bar did not follow the change');

            // And the last line out: no sum, and therefore no brackets around nothing.
            $browser->script("document.querySelector('.cart__line .cart__remove').click();");
            $browser->waitFor('.cart__empty', 10);
            $none = $browser->driver->executeScript($read)[0];
            fwrite(STDERR, 'P-616 bar with an empty cart: '.json_encode($none, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p616-bar-375-empty');

            $this->assertSame('', $none['sum'], 'the empty cart still names a sum');
            $this->assertSame('none', $none['open'], 'an empty cart is wearing a pair of brackets around nothing');
            $this->assertSame('none', $none['close']);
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
