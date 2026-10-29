<?php

namespace Tests\Browser;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesAMenuFixture;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-549: what a Feature test cannot say about the header's three lines of terms, the cart's count and sum and the fourth
 * messenger - whether they FIT. At 375 px the header is rows, and every row a line adds is a row the price of a product loses
 * from the first screen (P-450, 812 px). Measured in the very page the owner opens: the real bar under the header, the
 * pickup town, a cart of two lines. The header is measured WITH the new things and again with them hidden by a style (as
 * ProductCardTest measures the bar), so the number is what they cost, not what the header weighs. This test does NOT say
 * the cost is nil: it prints it, and keeps what has to be true whatever it is.
 */
class HeaderTermsTest extends DuskTestCase
{
    use CreatesAMenuFixture;
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    private function fixture(): void
    {
        $this->realCatalogue();
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        foreach (['p549-tent' => 'Прокат тримісного намету Alpine Lodge 3', 'p549-bag' => 'Прокат спальника Pinguin Comfort'] as $slug => $name) {
            $product = $this->product($slug, uk: $name);
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
            for ($day = 1; $day <= 14; $day++) {
                $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
            }
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 7600, 'is_available' => true, 'sort' => 0]);
        }
    }

    /** The Chrome of the run outlives a test, and so does its cookie: a cart bought in one test would be in the next one's header. */
    private function freshVisitor(Browser $browser): void
    {
        $browser->visit($this->origin().'/no-such-page-for-the-cookie/');
        $browser->driver->manage()->deleteAllCookies();
    }

    private function fillCart(Browser $browser): void
    {
        foreach (['p549-tent', 'p549-bag'] as $slug) {
            $browser->visit($this->origin().'/product/'.$slug.'/')->assertPresent('[data-calculator]');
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
            $browser->pause(700)->click('[data-cart-add] button')->waitForLocation('/cart/');
        }
    }

    private function hide(bool $terms, bool $whatsapp): string
    {
        return ($terms ? '' : 'body > header .shop-terms { display: none !important; } ').($whatsapp ? '' : 'body > header nav[aria-label="contacts"] a[href*="wa.me"] { display: none !important; }');
    }

    /** the JS expression for the cart's words: its own, or the bare word */
    private function words(bool $cart): string
    {
        return $cart ? 'window.p549Words' : "'Кошик'";
    }

    /** The header as the page draws it: the words and the boxes. */
    private const MEASURE = <<<'JS'
        const box = e => { if (!e) { return null; } const r = e.getBoundingClientRect(); return {l: Math.round(r.left), r: Math.round(r.right), t: Math.round(r.top + window.scrollY), b: Math.round(r.bottom + window.scrollY), h: Math.round(r.height), w: Math.round(r.width)}; };
        const header = document.querySelector('body > header');
        const link = n => Array.from(document.querySelectorAll('body > header nav[aria-label="contacts"] a')).find(a => a.textContent.trim() === n);
        const cart = document.querySelector('body > header nav[aria-label="menu"] a[href$="/cart/"]');
        const lines = Array.from(document.querySelectorAll('body > header .shop-terms li'));
        const cell = document.querySelector('.tariff td');
        return [{
            header: box(header), mark: box(document.querySelector('body > header > a:first-child')), terms: box(document.querySelector('body > header .shop-terms')),
            lines: lines.map(li => Object.assign(box(li), {text: li.textContent.trim(), fontPx: parseFloat(getComputedStyle(li).fontSize)})),
            cart: Object.assign(box(cart), {text: cart.textContent.trim(), lineH: parseFloat(getComputedStyle(cart).lineHeight)}),
            viber: box(link('Viber')), telegram: box(link('Telegram')), whatsapp: box(link('WhatsApp')), phone: box(document.querySelector('body > header nav[aria-label="contacts"] a')),
            price: cell ? box(cell) : null, scroll: document.documentElement.scrollWidth, viewport: window.innerWidth,
        }];
    JS;

    public function test_at_375_px_the_terms_the_cart_sum_and_whatsapp_fit_inside_the_window_and_their_cost_is_measured(): void
    {
        $this->fixture();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->freshVisitor($browser);
            $this->fillCart($browser);

            $browser->visit($this->origin().'/product/p549-tent/')->assertPresent('.tariff td');
            $with = $browser->script(self::MEASURE)[0][0];
            $browser->screenshot('p549-header-375');

            // The same page with what P-549 added taken out, and then each of the three put back ALONE: the terms (hidden by a
            // style), the cart's words (cut back to the bare word), WhatsApp (hidden). The header's height in each state is
            // what that one thing costs, in the very page it stands on.
            $state = fn (bool $terms, bool $cart, bool $whatsapp) => $browser->script(<<<JS
                document.getElementById('p549-state')?.remove();
                const style = document.createElement('style'); style.id = 'p549-state';
                style.textContent = '{$this->hide($terms, $whatsapp)}'; document.head.appendChild(style);
                const cart = document.querySelector('body > header nav[aria-label="menu"] a[href$="/cart/"]');
                window.p549Words = window.p549Words || cart.textContent;
                cart.textContent = {$this->words($cart)};
            JS);
            $height = fn () => $browser->script(self::MEASURE)[0][0];

            $state(false, false, false);
            $without = $height();
            $state(true, false, false);
            $termsOnly = $height();
            $state(false, true, false);
            $cartOnly = $height();
            $state(false, false, true);
            $whatsappOnly = $height();

            fwrite(STDERR, sprintf("\nP-549 header height at 375 px: all %d, none %d, terms alone %d, cart words alone %d, WhatsApp alone %d (price bottom: all %d, none %d)\n", $with['header']['h'], $without['header']['h'], $termsOnly['header']['h'], $cartOnly['header']['h'], $whatsappOnly['header']['h'], $with['price']['b'], $without['price']['b']));
            fwrite(STDERR, 'P-549 header at 375 px, with: '.json_encode($with, JSON_UNESCAPED_UNICODE).PHP_EOL);

            $this->assertLessThanOrEqual(375, $with['scroll'], 'the page slides sideways');
            $this->assertCount(3, $with['lines'], 'the three lines are on the page');
            $this->assertSame('м. Буча (самовивіз за домовленністю)', $with['lines'][0]['text']);
            foreach ($with['lines'] as $line) {
                $this->assertGreaterThanOrEqual(12, $line['fontPx'], 'a line of terms is not shrunk below 12 px to fit');
                $this->assertGreaterThanOrEqual(0, $line['l']);
                $this->assertLessThanOrEqual(375, $line['r'], "«{$line['text']}» sticks out on the right");
            }
            $this->assertMatchesRegularExpression('~^Кошик \(2\) на суму [\d ]+ грн$~u', $with['cart']['text']);
            $this->assertLessThanOrEqual($with['cart']['lineH'] * 1.5, $with['cart']['h'], 'the cart link is on one line');
            $this->assertSame($with['viber']['t'], $with['whatsapp']['t'], 'WhatsApp stands in the row of Viber, not under it');
            $this->assertSame($with['telegram']['t'], $with['whatsapp']['t']);
            $this->assertLessThanOrEqual(375, $with['whatsapp']['r']);

            // What they cost is NOT asserted to be nothing: it is the number printed above, and the owner weighs it against P-450 (ProductCardTest
            // holds the price on the first screen WITHOUT a cart in the header). Measured 2026-10-29: the three things together take ONE row,
            // 32 px, because they displace the same row (the menu moves under the mark). More than that is a second row, and is red here.
            $this->assertGreaterThanOrEqual($without['header']['h'], $with['header']['h']);
            $this->assertLessThanOrEqual($without['header']['h'] + 32, $with['header']['h'], 'the terms, the cart sum and WhatsApp together cost one row of the header, not two');
        });
    }

    public function test_with_an_empty_cart_the_three_lines_alone_cost_what_the_printed_number_says(): void
    {
        $this->fixture();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $this->freshVisitor($browser);
            $browser->visit($this->origin().'/product/p549-tent/')->assertPresent('.tariff td');
            $with = $browser->script(self::MEASURE)[0][0];
            $browser->script("const bare = document.createElement('style'); bare.textContent = 'body > header .shop-terms { display: none !important; }'; document.head.appendChild(bare);");
            $without = $browser->script(self::MEASURE)[0][0];
            $browser->screenshot('p549-header-375-empty-cart');

            fwrite(STDERR, sprintf("\nP-549 empty cart at 375 px: header with the terms %d, without %d; price bottom %d / %d; menu row top %d / %d; cart word %s\n", $with['header']['h'], $without['header']['h'], $with['price']['b'], $without['price']['b'], $with['cart']['t'], $without['cart']['t'], $with['cart']['text']));
            $this->assertSame('Кошик', $with['cart']['text'], 'an empty cart says the bare word');
            $this->assertLessThanOrEqual(375, $with['scroll']);
            $this->assertCount(3, $with['lines']);
        });
    }

    public function test_on_a_computer_the_three_lines_stand_beside_the_mark_and_the_page_does_not_slide(): void
    {
        $this->fixture();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $this->freshVisitor($browser);
            $this->fillCart($browser);
            $browser->visit($this->origin().'/product/p549-bag/')->assertPresent('.tariff td');
            $m = $browser->script(self::MEASURE)[0][0];
            $browser->screenshot('p549-header-1280');
            fwrite(STDERR, "\nP-549 header at 1280 px: ".json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);

            $this->assertLessThanOrEqual(1280, $m['scroll']);
            $this->assertCount(3, $m['lines']);
            $this->assertGreaterThanOrEqual($m['mark']['r'], $m['terms']['l'], 'the lines stand to the right of the mark, not over it');
            $this->assertMatchesRegularExpression('~^Кошик \(2\) на суму [\d ]+ грн$~u', $m['cart']['text']);
            $this->assertSame($m['viber']['t'], $m['whatsapp']['t']);
            $this->assertLessThanOrEqual(1280, $m['whatsapp']['r']);
        });
    }
}
