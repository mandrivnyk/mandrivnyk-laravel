<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-421: on a product page at 375 px the phone, Viber and Telegram links of the header are REACHABLE - drawn,
 * inside the window, and on top (the element under the middle of each is the link itself), with the page not
 * sliding sideways. The Feature test holds that the links are in the markup of every view; only a real Chrome
 * can say they are seen.
 * P-626: the cart wears the SOLAR theme from that card on, as the home, the category and the product
 * already do, so the page read here for the STOREFRONT's frame is `/favourites/` - one that still
 * wears it, needs no fixture and is not rate-limited (the sign-in page is, and twenty guards knocking
 * on it turned the browser suite red with 429s). The frame is leaving the site page by page; when the last one goes,
 * these claims go with it rather than being pointed at a fourth page.
 */
class ContactsInTheHeaderTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    public function test_at_375_px_the_three_contact_links_of_the_header_are_visible_on_a_product_page(): void
    {
        $category = $this->category('contacts-cat');
        $product = $this->product('contacts-tent');
        $category->products()->attach($product->id, ['sort' => 0]);
        $product->update(['catalogue_category_id' => $category->id]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => $day * 100]);
        }

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit('http://'.config('sites.prokat.host').':8000/account/login/')
                ->assertPresent('> header nav[aria-label="contacts"]');

            $seen = $browser->script(<<<'JS'
                return Array.from(document.querySelectorAll('body > header nav[aria-label="contacts"] a')).map(a => {
                    const r = a.getBoundingClientRect();
                    const top = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
                    return [a.getAttribute('href'), r.width, r.height, r.left, r.right, r.top, r.bottom, top === a || a.contains(top), getComputedStyle(a).visibility, getComputedStyle(a).display];
                }).concat([[document.documentElement.scrollWidth, window.innerWidth, window.innerHeight]]);
            JS)[0];

            $browser->screenshot('contacts-in-the-header-375');

            [$pageWidth, $viewport, $height] = array_pop($seen);
            $this->assertSame(375, $viewport, 'the window really is 375 px wide');
            $this->assertLessThanOrEqual($viewport, $pageWidth, 'the page slides sideways');
            $this->assertCount(4, $seen, 'phone, Viber, Telegram and (P-549) WhatsApp');

            foreach ($seen as [$href, $w, $h, $left, $right, $top, $bottom, $onTop, $visibility, $display]) {
                $this->assertGreaterThan(0, $w, "{$href} has no width");
                $this->assertGreaterThan(0, $h, "{$href} has no height");
                $this->assertGreaterThanOrEqual(0, $left, "{$href} sticks out on the left");
                $this->assertLessThanOrEqual($viewport, $right, "{$href} sticks out on the right");
                $this->assertGreaterThanOrEqual(0, $top, "{$href} is above the window");
                $this->assertLessThanOrEqual($height, $bottom, "{$href} is below the first screen");
                $this->assertTrue($onTop, "{$href} is covered by something else");
                $this->assertSame('visible', $visibility);
                $this->assertNotSame('none', $display);
            }
            $this->assertStringStartsWith('tel:', $seen[0][0]);
            $this->assertStringStartsWith('viber://', $seen[1][0]);
            $this->assertStringStartsWith('https://t.me/', $seen[2][0]);
            $this->assertStringStartsWith('https://wa.me/', $seen[3][0]);
        });
    }

    /**
     * P-613: the three ways to write are signs a thumb can hit, and «Вхід» stands at the right end of its row.
     *
     * The numbers are rectangles because the card is about numbers: 44x44 px is WCAG 2.5.5 (AAA) and Apple's
     * HIG, Material asks 48 dp with about 8 between, and WCAG 2.2's AA floor is 24 - so what is measured here
     * is the target of each LINK, not the size of the drawing inside it, and the gap between neighbours.
     *
     * The name is measured too, and from `aria-label`, because the words left the screen with this card: a sign
     * with no accessible name is not a smaller link, it is an unreadable one.
     */
    public function test_at_375_px_the_ways_to_write_are_signs_a_thumb_can_hit(): void
    {
        $this->product('p613-tent');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit('http://'.config('sites.prokat.host').':8000/account/login/')
                ->assertPresent('> header nav[aria-label="contacts"]');

            $m = $browser->driver->executeScript(<<<'JS'
                const box = (el) => { const r = el.getBoundingClientRect(); return {left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top), bottom: Math.round(r.bottom), w: Math.round(r.width), h: Math.round(r.height)}; };
                const ways = [...document.querySelectorAll('body > header nav[aria-label="contacts"] .contact-way')].map(a => ({
                    name: a.getAttribute('aria-label'),
                    href: a.getAttribute('href'),
                    words: a.textContent.trim(),
                    // P-617: the sign is a coloured drawing in the markup now, not a one-colour mask, so what is
                    // read is the drawing itself and the brand colour it is filled with.
                    sign: a.querySelector('svg') ? a.querySelector('svg').getAttribute('width') : null,
                    colours: [...a.querySelectorAll('svg [fill]')].map(n => n.getAttribute('fill')),
                    hidden: a.querySelector('svg') ? a.querySelector('svg').getAttribute('aria-hidden') : null,
                    painted: a.querySelector('svg') ? Math.round(a.querySelector('svg').getBoundingClientRect().width) : 0,
                    box: box(a),
                }));
                // P-450/P-613: the 44 px targets reach into the 6 px gaps above and below their row, so the one
                // thing that must be asked is whether they took anybody else's tap: what is under the middle of
                // each neighbour has to be that neighbour.
                const onTop = (el) => { const r = el.getBoundingClientRect(); const o = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return o === el || el.contains(o); };
                const neighbours = [...document.querySelectorAll('body > header nav[aria-label="language"] a, body > header nav[aria-label="language"] span, body > header nav[aria-label="menu"] a, body > header .shop-terms li')]
                    .map(el => [el.textContent.trim().slice(0, 20), onTop(el)]);
                const phone = document.querySelector('body > header nav[aria-label="contacts"] a[href^="tel:"]');
                const login = document.querySelector('body > header nav[aria-label="account"] a');
                return [{
                    ways: ways,
                    neighbours: neighbours,
                    phone: {words: phone.textContent.trim(), href: phone.getAttribute('href'), box: box(phone)},
                    login: {words: login.textContent.trim(), box: box(login)},
                    frame: box(document.querySelector('body > header')),
                    padding: parseFloat(getComputedStyle(document.querySelector('body > header')).paddingRight),
                    scroll: document.documentElement.scrollWidth,
                    inner: window.innerWidth,
                }];
            JS)[0];
            fwrite(STDERR, "\nP-613 header at 375 px: ".json_encode($m, JSON_UNESCAPED_UNICODE).PHP_EOL);
            $browser->screenshot('p613-header-375');

            $this->assertCount(3, $m['ways'], 'Viber, Telegram and WhatsApp');
            $this->assertSame(['Viber', 'Telegram', 'WhatsApp'], array_column($m['ways'], 'name'), 'the three lost their accessible names');

            foreach ($m['ways'] as $way) {
                $this->assertSame('', $way['words'], "{$way['name']} is still a word on the screen");
                $this->assertSame('22', $way['sign'], "{$way['name']} has no sign drawn");
                $this->assertSame(22, $way['painted'], "{$way['name']}'s sign is not on the screen at its own size");
                $this->assertSame('true', $way['hidden'], "{$way['name']}'s sign reaches the accessibility tree: the label is the link's");
                $this->assertGreaterThanOrEqual(44, $way['box']['w'], "{$way['name']} is narrower than 44 px");
                $this->assertGreaterThanOrEqual(44, $way['box']['h'], "{$way['name']} is shorter than 44 px");
                $this->assertLessThanOrEqual($m['inner'], $way['box']['right'], "{$way['name']} sticks out on the right");
            }
            // P-617: the brand colours, which is what tells the three apart at a glance - in one colour Viber and
            // WhatsApp are both a handset in a bubble, and that is the defect this card was written for.
            $this->assertSame(['#7360F2', '#ffffff'], $m['ways'][0]['colours'], 'Viber is not purple');
            $this->assertSame(['#26A5E4', '#ffffff'], $m['ways'][1]['colours'], 'Telegram is not blue');
            $this->assertSame(['#25D366', '#ffffff'], $m['ways'][2]['colours'], 'WhatsApp is not green');
            $this->assertNotSame($m['ways'][0]['colours'][0], $m['ways'][2]['colours'][0], 'Viber and WhatsApp are the same colour again');

            $this->assertStringStartsWith('viber://', (string) $m['ways'][0]['href']);
            $this->assertStringStartsWith('https://t.me/', (string) $m['ways'][1]['href']);
            $this->assertStringStartsWith('https://wa.me/', (string) $m['ways'][2]['href']);

            // Eight between neighbours, so the thumb does not land on the next one.
            foreach ([[0, 1], [1, 2]] as [$a, $b]) {
                $gap = $m['ways'][$b]['box']['left'] - $m['ways'][$a]['box']['right'];
                $this->assertGreaterThanOrEqual(8, $gap, "{$m['ways'][$a]['name']} and {$m['ways'][$b]['name']} are {$gap} px apart");
            }

            // Nothing below or above the signs lost its tap to them.
            foreach ($m['neighbours'] as [$words, $reachable]) {
                $this->assertTrue($reachable, "«{$words}» is covered by something else - most likely by a 44 px target of this card");
            }

            // The phone is still a number one can read, and still dials.
            $this->assertNotSame('', $m['phone']['words'], 'the phone became a sign too');
            $this->assertStringStartsWith('tel:', (string) $m['phone']['href']);

            // «Вхід» at the right end of its row, and level with whatever stands beside it.
            $this->assertSame('Вхід', $m['login']['words']);
            $right = $m['frame']['right'] - $m['padding'];
            $this->assertLessThanOrEqual(2, abs($right - $m['login']['box']['right']), 'the way in is not at the right end of the header');
            $this->assertLessThanOrEqual($m['inner'], $m['scroll'], 'the page slides sideways');
        });
    }
}
