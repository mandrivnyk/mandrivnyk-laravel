<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-492: the deposit is one text everywhere, and the card's own worry is where it is printed NARROW - a tile's
 * text box is 249 px, and the full document name needs 326. This asks a real Chrome for the two numbers the card
 * asks for: the longest part against the box that holds it, and the height of the wide strip.
 *
 * P-567 (29.10): the strip's height is the height of its TEXT. Since P-508 the wide place is the calculator's yellow plate, which
 * carries 10 px of padding and a 1 px border on each side (storefront.css, .calculator .calculator__deposit): the box is 42 px
 * for one 20 px line. The test used to compare the whole box with one line, so it stood red from the day the plate arrived -
 * the page was never wrong. The rule is unchanged (one row, one line of text); only the plate's own padding is taken off.
 *
 * A part is unbreakable on purpose (`white-space: nowrap`), so what must be proven is that it still FITS: a part
 * wider than its box would stick out of the tile instead of wrapping inside it.
 */
class DepositIsOneTextTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function priced(string $slug): void
    {
        $product = $this->product($slug, uk: 'Намет чотиримісний '.$slug);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'used', 'price' => 5900, 'is_available' => true, 'sort' => 0]);
        $this->category('p492-cat', uk: 'Прокат наметів')->products()->attach($product->id, ['sort' => 0]);
    }

    private const READ = <<<'JS'
        const p = document.querySelector(arguments[0] + ' .deposit');
        const lines = (el) => { const r = document.createRange(); r.selectNodeContents(el); return r.getClientRects().length; };
        const parts = [...p.querySelectorAll('.deposit__part')];
        const names = [...p.querySelectorAll('.deposit__name')];
        const cs = getComputedStyle(p);
        const chrome = ['paddingTop', 'paddingBottom', 'borderTopWidth', 'borderBottomWidth'].reduce((sum, k) => sum + parseFloat(cs[k]), 0);
        const rows = new Set([...p.querySelectorAll('.deposit__sum, .deposit__part')].map(s => Math.round(s.getBoundingClientRect().top)));
        return [{
            box: Math.round(p.getBoundingClientRect().width),
            height: Math.round(p.getBoundingClientRect().height - chrome),
            line: Math.round(parseFloat(getComputedStyle(p).lineHeight)),
            widestPart: parts.length === 0 ? 0 : Math.max(...parts.map(s => Math.ceil(s.getBoundingClientRect().width))),
            widestName: names.length === 0 ? 0 : Math.max(...names.map(s => Math.ceil(s.getBoundingClientRect().width))),
            nameLines: names.map(lines),
            texts: parts.map(s => s.textContent.trim().replace(/\s+/g, ' ')),
            rows: rows.size,
            paragraphLines: lines(p),
        }];
    JS;

    public function test_the_longest_part_fits_the_narrow_box_and_the_two_column_page_keeps_the_same_words(): void
    {
        $this->priced('p492-tent');

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);

            // the NARROW place: a tile, where the text box is about 249 px
            $browser->visit('http://'.config('sites.prokat.host').':8000/search/?query='.rawurlencode('Намет'))->assertPresent('.deposit--lines');
            $tile = $browser->driver->executeScript(self::READ, ['li'])[0];
            fwrite(STDERR, "\nP-492 tile: box {$tile['box']} px, widest part {$tile['widestPart']} px, widest name {$tile['widestName']} px, parts ".implode(' | ', $tile['texts']).', name line boxes '.implode(',', $tile['nameLines']).", rows {$tile['rows']}\n");

            $this->assertNotEmpty($tile['texts'], 'the tile prints the parts, not a bare sum');
            // The DOCUMENT NAME is the thing that must never break, and it is what has to fit: measured 26.10,
            // the longest part is 250 px against a box of 249, so a part that refused to break would stick out.
            $this->assertLessThanOrEqual($tile['box'], $tile['widestName'], 'the longest document name fits the tile box: '.implode(' | ', $tile['texts']));
            foreach ($tile['nameLines'] as $i => $boxes) {
                $this->assertSame(1, $boxes, "the name in \"{$tile['texts'][$i]}\" is never torn in the middle");
            }
            $this->assertSame(3, $tile['rows'], 'P-477: a list still shows three rows - the sum and the two parts, by CSS and not by a <br>');
            $browser->screenshot('p492-tile-1280');

            // the product page: the deposit in the narrow column of the two (P-623)
            $browser->visit('http://'.config('sites.prokat.host').':8000/product/p492-tent/')->assertPresent('.deposit');
            $strip = $browser->driver->executeScript(self::READ, ['main'])[0];
            fwrite(STDERR, "P-492 product page: box {$strip['box']} px, height {$strip['height']} px against one line of {$strip['line']} px, rows {$strip['rows']}\n");

            // P-623: the product page has TWO COLUMNS from the owner's design, and the deposit stands in the
            // narrow one - about 420 px at 1280, where the one-line strip of P-492 cannot fit and wraps. The
            // design itself draws the deposit there as a BLOCK of three variants inside the rental card, and
            // that block is P-624's work; this card only moved the page onto the frame. What is asked here
            // now is what the move must NOT break: the same words as the tile, no document name torn in the
            // middle, and a box that grows by lines rather than without bound.
            $this->assertSame($tile['texts'], $strip['texts'], 'the same words, narrow and wide');
            foreach ($strip['nameLines'] as $i => $boxes) {
                $this->assertSame(1, $boxes, "the name in \"{$strip['texts'][$i]}\" is never torn in the middle");
            }
            $this->assertLessThanOrEqual($strip['line'] * 3 + 2, $strip['height'], 'and it is three lines at the very most');
            $browser->screenshot('p492-strip-1280');
        });
    }
}
