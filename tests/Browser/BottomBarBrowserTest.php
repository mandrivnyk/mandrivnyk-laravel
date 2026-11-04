<?php

namespace Tests\Browser;

use App\Modules\Sites\Support\GuestLists;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-589: the sticky bar at the bottom of the storefront, in a real Chrome.
 *
 * Why a browser and not a reading of the stylesheet: «it stays at the bottom while the page scrolls», «it does not
 * cover the end of the page» and «four cells fit at 375 px» are geometry after the browser has applied the rules,
 * and the cheap way of asking - a rectangle - is the wrong one for a cell whose word is clipped (P-585 paid for
 * that: `getBoundingClientRect()` called a hidden thing visible). `checkVisibility()` is asked instead.
 */
class BottomBarBrowserTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    private const READ = <<<'JS'
        const bar = document.querySelector('[data-bottom-bar]');
        const box = bar.getBoundingClientRect();
        // P-623: in the SOLAR frame the footer stands inside the page's container, not as a child of the
        // body. What is asked here is the FOOTER, not where it hangs in the tree.
        const footer = document.querySelector('footer').getBoundingClientRect();
        const cells = [].map.call(bar.querySelectorAll('[data-bar-node]'), li => ({
            node: li.getAttribute('data-bar-node'),
            seen: li.checkVisibility(),
            left: Math.round(li.getBoundingClientRect().left),
            right: Math.round(li.getBoundingClientRect().right),
            // The word's WIDTH, not checkVisibility(): on a phone it is clipped to a pixel (clip-path), and
            // checkVisibility() answers about display, visibility, content-visibility and opacity - it says
            // «visible» of a clipped element, which is right and not what is asked here. P-585 paid for the
            // mirror of this mistake: a rectangle called a closed <details> visible.
            word: Math.round(li.querySelector('.bottom-bar__word').getBoundingClientRect().width),
            wordSeen: li.querySelector('.bottom-bar__word').checkVisibility(),
            name: li.querySelector('a').textContent.replace(/\s+/g, ' ').trim(),
            count: li.querySelector('[data-bar-count]').textContent,
        }));
        return [{
            viewport: window.innerWidth,
            height: window.innerHeight,
            available: document.documentElement.clientWidth,
            page: document.documentElement.scrollWidth,
            position: getComputedStyle(bar).position,
            barTop: Math.round(box.top),
            barBottom: Math.round(box.bottom),
            barHeight: Math.round(box.height),
            footerBottom: Math.round(footer.bottom),
            scrolled: Math.round(window.scrollY),
            pageHeight: Math.round(document.documentElement.scrollHeight),
            left: Math.round(document.body.getBoundingClientRect().left),
            cells,
        }];
    JS;

    public function test_on_a_wide_screen_it_sits_at_the_foot_of_the_window_and_stays_there(): void
    {
        $this->product('p589-tent');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1600, 900);
            $browser->visit($this->origin().'/product/p589-tent/');
            $seen = $browser->driver->executeScript(self::READ)[0];

            $this->assertSame('fixed', $seen['position']);
            $this->assertSame(46, $seen['barHeight'], 'legacy\'s own 46 px (#fixed_toolbar)');
            $this->assertSame($seen['height'], $seen['barBottom'], 'its bottom edge is the window\'s bottom edge');
            $this->assertSame(['favourites', 'compare', 'viewed', 'cart'], array_column($seen['cells'], 'node'));
            foreach ($seen['cells'] as $cell) {
                $this->assertTrue($cell['seen'], $cell['node'].' is on the screen');
                $this->assertGreaterThan(20, $cell['word'], $cell['node'].' says its word on a wide screen');
                $this->assertNotSame('', $cell['name']);
            }
            $this->assertSame('Вибране 0', $seen['cells'][0]['name']);

            // And it is still there at the very bottom of a scrolled page, with the footer finishing ABOVE it:
            // that is the padding under the page doing its work, and it is the half of «sticky» that can go wrong.
            $browser->script('window.scrollTo(0, document.body.scrollHeight);');
            $after = $browser->driver->executeScript(self::READ)[0];
            // «Really scrolled» is asked of the PAGE, not of a number of pixels: it moved, and it moved to its
            // very end. The number here was 100 px, which was nothing but this fixture's own height - and when
            // P-619 gave the footer the theme's vector mark in place of the old site's raster one, the page lost
            // about a hundred pixels and a true claim went red at 91. A page shorter than the window would still
            // be caught, and by the thing that matters.
            $this->assertGreaterThan(0, $after['scrolled'], 'the page really scrolled');
            $this->assertGreaterThanOrEqual($after['pageHeight'] - 2, $after['scrolled'] + $after['height'], 'and it is scrolled to its very end');
            $this->assertSame($after['height'], $after['barBottom'], 'the bar did not scroll away with the page');
            $this->assertLessThanOrEqual($after['barTop'], $after['footerBottom'], 'the end of the page is not under the bar');

            $browser->screenshot('p589-bar-wide');
        });
    }

    public function test_on_a_phone_four_cells_fit_and_the_word_becomes_the_links_name(): void
    {
        $this->product('p589-tent');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 700);
            $browser->visit($this->origin().'/product/p589-tent/');
            $seen = $browser->driver->executeScript(self::READ)[0];

            $this->assertLessThanOrEqual($seen['viewport'], $seen['page'], "the page slides sideways: {$seen['page']} in {$seen['viewport']}");
            foreach ($seen['cells'] as $cell) {
                $this->assertTrue($cell['seen'], $cell['node'].' is on the screen at 375 px');
                $this->assertLessThanOrEqual(1, $cell['word'], $cell['node'].': the word takes no room at 375 px');
                // And it is still THERE - clipped, not removed - so it is read out and found by a search.
                $this->assertTrue($cell['wordSeen'], $cell['node'].': the word is clipped, not taken off the page');
                // Clipped and still the link's name: a reader who hears the bar is told which list each cell is.
                $this->assertStringContainsString(['favourites' => 'Вибране', 'compare' => 'Порівняння', 'viewed' => 'Переглянуті', 'cart' => 'Кошик'][$cell['node']], $cell['name']);
                $this->assertGreaterThanOrEqual(0, $cell['left']);
                $this->assertLessThanOrEqual($seen['available'], $cell['right']);
            }
            $this->assertSame(0, $seen['cells'][0]['left'], 'the four cells share the whole width on a phone');
            $this->assertSame($seen['available'], $seen['cells'][3]['right']);

            $browser->screenshot('p589-bar-phone');
        });
    }

    public function test_the_keyboard_reaches_every_cell_and_the_helper_moves_the_numbers(): void
    {
        $this->product('p589-tent');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $browser->visit($this->origin().'/product/p589-tent/');

            // Every cell is a link, so the keyboard reaches it; what is asked here is that it is reachable AND
            // seen when it is, which is the pair a focus ring needs.
            $reached = $browser->driver->executeScript(<<<'JS'
                const out = [];
                document.querySelectorAll('[data-bottom-bar] a').forEach(a => {
                    a.focus();
                    out.push([document.activeElement === a, a.checkVisibility(), getComputedStyle(a).outlineStyle]);
                });
                return out;
            JS);
            $this->assertCount(4, $reached);
            foreach ($reached as $index => [$focused, $seen]) {
                $this->assertTrue($focused, "cell {$index} takes the focus");
                $this->assertTrue($seen, "cell {$index} is visible while focused");
            }

            // The one thing the script owns: the flash and the numbers. P-590/591/592 and P-593 come through here.
            $flash = $browser->driver->executeScript(<<<'JS'
                window.storefrontBar.highlight('cart');
                window.storefrontBar.setCount('viewed', 7);
                window.storefrontBar.cart(2, '1 100 грн');
                const cart = document.querySelector('[data-bar-node="cart"]');
                const viewed = document.querySelector('[data-bar-node="viewed"]');
                return [{
                    lit: cart.classList.contains('is-added'),
                    paint: getComputedStyle(cart.querySelector('a')).backgroundColor,
                    ink: getComputedStyle(cart.querySelector('a')).color,
                    viewed: viewed.querySelector('[data-bar-count]').textContent,
                    heard: viewed.querySelector('[data-bar-count]').getAttribute('aria-label'),
                    count: cart.querySelector('[data-bar-count]').textContent,
                    sum: cart.querySelector('[data-bar-sum]').textContent,
                }];
            JS)[0];

            $this->assertTrue($flash['lit'], 'the cart cell flashes, as legacy\'s #ft_cart does');
            $this->assertSame('rgb(192, 78, 0)', $flash['paint'], 'the flash is the orange the stylesheet names');
            $this->assertSame('rgb(255, 255, 255)', $flash['ink']);
            $this->assertSame('7', $flash['viewed']);
            $this->assertSame('7 у списку', $flash['heard'], 'the number a reader hears moved with the number on screen');
            $this->assertSame('2', $flash['count']);
            $this->assertSame('1 100 грн', $flash['sum']);

            $browser->screenshot('p589-bar-flash');
        });
    }

    /** The three counters stand on a page served to a visitor whose browser already holds a list. */
    public function test_a_cookie_written_in_the_browser_is_counted_by_the_server(): void
    {
        $product = $this->product('p589-tent');

        $this->browse(function (Browser $browser) use ($product) {
            $this->viewport($browser, 1280, 900);
            $browser->visit($this->origin().'/product/p589-tent/');
            $browser->script("document.cookie = '".GuestLists::VIEWED.'='.$product->id."; path=/';");
            $browser->refresh();

            $this->assertSame('1', $browser->driver->executeScript('return document.querySelector(\'[data-bar-node="viewed"] [data-bar-count]\').textContent;'));
        });
    }
}
