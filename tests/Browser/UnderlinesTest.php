<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-473: the line under a link says "this is a link" or "you are here"; where it said neither it is gone. In a real Chrome, because a line
 * is a computed style and no test that reads the stylesheet sees the rule that wins.
 *
 * Gone: the trail's links on hover, and the language switch's other language at rest (the browser gave it a line because no rule said otherwise).
 * The side catalogue (hover and keyboard focus) is pinned in StorefrontMenuTest, beside its focus ring. Kept on purpose, and pinned here so
 * that a sweeping `a { text-decoration: none }` cannot pass: the links inside a text keep theirs (the product's tags and the guide link are text).
 */
class UnderlinesTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function at8000(string $path): string
    {
        return 'http://'.config('sites.prokat.host').':8000'.$path;
    }

    private function tree(): void
    {
        $top = $this->category('p473-top', uk: 'Прокат туристичного спорядження');
        $leaf = $this->category('p473-leaf', uk: '3-м намети');
        $leaf->update(['parent_id' => $top->id]);
        $product = $this->product('p473-tent', uk: 'Прокат тримісного намету');
        $product->categories()->attach($leaf->id);
        $product->update(['catalogue_category_id' => $leaf->id]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
    }

    /** The computed line, colour and focus ring of the first link that is really drawn under the selector. */
    private function read(Browser $browser, string $selector): array
    {
        return $browser->driver->executeScript(<<<'JS'
            const a = [...document.querySelectorAll(arguments[0])].find(a => a.getBoundingClientRect().height > 0);
            const c = getComputedStyle(a);
            return [{href: a.getAttribute('href'), line: c.textDecorationLine, color: c.color, outline: c.outlineStyle, width: c.outlineWidth}];
        JS, [$selector])[0];
    }

    public function test_the_trail_and_the_language_switch_carry_no_line_and_the_trail_still_answers_in_colour(): void
    {
        $this->tree();

        $this->browse(function (Browser $browser) {
            foreach ([[1280, 900], [375, 812]] as [$width, $height]) {
                $this->viewport($browser, $width, $height);
                $browser->visit($this->at8000('/product/p473-tent/'))->assertPresent('nav.trail');

                $rest = $this->read($browser, 'nav.trail li:nth-last-child(2) a');
                $browser->mouseover('nav.trail li:nth-last-child(2) a');
                $hover = $this->read($browser, 'nav.trail li:nth-last-child(2) a');
                $this->assertSame('none', $rest['line'], "the trail at {$width} px: no line at rest");
                $this->assertSame('none', $hover['line'], "the trail at {$width} px: no line on hover either (P-473)");
                $this->assertNotSame($rest['color'], $hover['color'], "the trail at {$width} px: the hover still answers, in colour");

                $other = $this->read($browser, 'body > header nav[aria-label="language"] a[hreflang]');
                $this->assertSame('none', $other['line'], "the other language at {$width} px: a control, no line the browser gave by default (P-473)");
                $span = $browser->script('const s = document.querySelector(\'body > header nav[aria-label="language"] span\'); return [getComputedStyle(s).fontWeight, getComputedStyle(s).color];')[0];
                $this->assertSame('600', $span[0], 'the current language stays heavier, which is how it is told from the other one');
                $this->assertNotSame($span[1], $other['color'], 'and in another colour');
                $browser->screenshot("p473-trail-language-{$width}");
            }
        });
    }

    /** P-473, owner 26.10: the whole header, not only the language switch. The count is read from the page, and what is kept is read beside it. */
    public function test_not_one_link_in_the_header_carries_a_line_while_the_way_out_still_does(): void
    {
        $this->tree();

        $this->browse(function (Browser $browser) {
            foreach ([[1280, 900], [375, 812]] as [$width, $height]) {
                $this->viewport($browser, $width, $height);
                $browser->visit($this->at8000('/product/p473-tent/'))->assertPresent('header nav[aria-label="account"]');

                [$drawn, $lined] = $browser->driver->executeScript(<<<'JS'
                    const links = [...document.querySelectorAll('body > header a')].filter(a => a.getBoundingClientRect().height > 0);
                    return [links.length, links.filter(a => getComputedStyle(a).textDecorationLine !== 'none').length];
                JS);
                $this->assertGreaterThanOrEqual(7, $drawn, "the scan found the header at {$width} px");
                $this->assertSame(0, $lined, "no link of the header carries a line at {$width} px (P-473, owner 26.10)");

                // The way out is a BUTTON, so a rule about `a` cannot reach it - injected here the way a text link is injected below.
                $line = $browser->script(<<<'JS'
                    const b = document.createElement('button');
                    b.textContent = 'x';
                    document.querySelector('body > header nav[aria-label="account"]').appendChild(b);
                    const line = getComputedStyle(b).textDecorationLine;
                    b.remove();
                    return line;
                JS)[0];
                $this->assertSame('underline', $line, "the way out keeps its declared line at {$width} px: it is all that says the button behaves like a link");
                $browser->screenshot("p473-header-{$width}");
            }
        });
    }

    public function test_a_link_inside_a_text_keeps_its_line(): void
    {
        $this->tree();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $browser->visit($this->at8000('/product/p473-tent/'));
            // the rule that names nothing but `a` is the one that gives a text link its line: the sweeping fix would put 'none' here
            $line = $browser->script("const a = document.createElement('a'); a.href = '/x/'; a.textContent = 'x'; document.querySelector('main').appendChild(a); return getComputedStyle(a).textDecorationLine;")[0];
            $this->assertSame('underline', $line, 'a bare link in the page body is underlined, as before');
        });
    }
}
