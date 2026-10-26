<?php

namespace Tests\Browser;

use App\Modules\Rental\Enums\AttributeValueType;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesFilterableCategory;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-469: the storefront told nothing apart. A section button, a product tile and the closed filter were three white boxes with a
 * hairline, and the rows of the price table were told apart by a line almost as pale as the page. tests/Feature/Sites reads the
 * stylesheet; this asks a real Chrome what the page MEASURES, because "the button is not a tile" is a thing of computed pixels.
 *
 * The sections are the seven of production's tents category (its own names, the longest and the shortest among them), so the
 * ragged row of the owner's screenshot is reproduced rather than imagined.
 */
class SectionButtonsTest extends DuskTestCase
{
    use CreatesFilterableCategory;
    use CreatesStorefrontRecords;

    private const SECTIONS = ['Прокат зимових наметів', 'Прокат кемпінгових наметів', '2-м намети', '3-м намети', '4-м намети', '1-м намети', 'Тенти, шатри'];

    private function page(): void
    {
        $parent = $this->category('p469-tents', uk: 'Прокат наметів');
        foreach (self::SECTIONS as $i => $name) {
            $this->category("p469-section-{$i}", uk: $name)->update(['parent_id' => $parent->id, 'sort' => $i]);
        }

        $class = $this->characteristic($parent, 'klass_palatki', AttributeValueType::Varchar, 'Клас палатки');
        $options = [$this->option($class, 'Легка'), $this->option($class, 'Туристична')];
        foreach (range(1, 5) as $n) {
            $product = $this->product("p469-m{$n}", uk: "Намет {$n}");
            $parent->products()->attach($product->id, ['sort' => $n]);
            $product->update(['catalogue_category_id' => $parent->id]);
            $this->give($product, $class, $options[$n % 2]);
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 7]);
            foreach (range(1, 7) as $day) {
                $tariff->tiers()->create(['day' => $day, 'price' => $day * 100]);
            }
        }
    }

    private const READ = <<<'JS'
        const css = (e, p) => getComputedStyle(e)[p];
        // P-491: the VISIBLE button is the `a`; the `li` is a grid cell and is level with its neighbours by
        // definition (align-self: stretch), so measuring it guards nothing. Cell heights stay in the output.
        const cells = [...document.querySelectorAll('ul.subcategories > li')];
        const buttons = cells.map(li => li.querySelector('a'));
        const heights = buttons.map(a => Math.round(a.getBoundingClientRect().height));
        const cellHeights = cells.map(li => Math.round(li.getBoundingClientRect().height));
        const rowSpreads = {};
        buttons.forEach(a => { const r = a.getBoundingClientRect(); (rowSpreads[Math.round(r.top + window.scrollY)] = rowSpreads[Math.round(r.top + window.scrollY)] || []).push(Math.round(r.height)); });
        const first = buttons[0];
        const summary = document.querySelector('details.filter > summary');
        const filter = document.querySelector('details.filter');
        const cell = document.querySelector('.rental-price-table__table tbody th[scope=row]');
        const price = document.querySelector('.rental-price-table__table tbody td');
        const channels = c => c.match(/\d+/g).slice(0, 3).map(Number);
        const saturation = c => { const [r, g, b] = channels(c).map(v => v / 255); const hi = Math.max(r, g, b), lo = Math.min(r, g, b); return hi === lo ? 0 : (hi - lo) / (1 - Math.abs(hi + lo - 1)); };
        return [{
            count: buttons.length,
            heights: heights,
            cellHeights: cellHeights,
            spread: Math.max(...heights) - Math.min(...heights),
            rowSpread: Math.max(...Object.values(rowSpreads).map(r => Math.max(...r) - Math.min(...r))),
            border: css(first, 'borderTopWidth') + ' ' + css(first, 'borderTopColor'),
            minHeight: css(first, 'minHeight'),
            textAlign: css(first, 'textAlign'),
            justify: css(first, 'justifyContent'),
            filterBackground: css(filter, 'backgroundColor'),
            filterBorder: css(filter, 'borderTopWidth') + ' ' + css(filter, 'borderTopColor'),
            summaryBackground: css(summary, 'backgroundColor'),
            summarySaturation: Math.round(saturation(css(summary, 'backgroundColor')) * 100),
            summaryHeight: Math.round(summary.getBoundingClientRect().height),
            filterOpen: filter.open,
            sides: ['Top', 'Right', 'Bottom', 'Left'].map(s => css(cell, 'border' + s + 'Width')).join(' '),
            priceSides: ['Top', 'Right', 'Bottom', 'Left'].map(s => css(price, 'border' + s + 'Width')).join(' '),
            scroll: document.documentElement.scrollWidth,
        }];
    JS;

    public function test_the_section_buttons_are_buttons_of_one_height_the_closed_filter_is_a_control_and_every_cell_of_the_price_table_is_boxed(): void
    {
        $this->page();

        foreach ([[1280, 900], [375, 812]] as [$width, $height]) {
            $this->browse(function (Browser $browser) use ($width, $height) {
                $this->viewport($browser, $width, $height);
                $browser->visit('http://'.config('sites.prokat.host').':8000/category/p469-tents/')->assertPresent('details.filter');
                $m = $browser->script(self::READ)[0][0];
                $browser->screenshot("p469-section-buttons-{$width}");
                $browser->scrollIntoView('.rental-price-table')->screenshot("p469-price-table-{$width}");

                fwrite(STDERR, sprintf(
                    "\nP-469 at %d px: sections %d, button heights %s (grid cells %s), spread %d px; border %s; min-height %s; align %s/%s; filter box %s border %s, summary %s (saturation %d%%, %d px high); cell borders %s / %s\n",
                    $width, $m['count'], implode(',', $m['heights']), implode(',', $m['cellHeights']), $m['spread'], $m['border'], $m['minHeight'], $m['textAlign'], $m['justify'], $m['filterBackground'], $m['filterBorder'],
                    $m['summaryBackground'], $m['summarySaturation'], $m['summaryHeight'], $m['sides'], $m['priceSides'],
                ));

                $this->assertSame(7, $m['count']);
                $this->assertSame('1px rgb(204, 204, 204)', $m['border'], 'the edge of production\'s .btn, #ccc');
                $this->assertSame('64px', $m['minHeight']);
                $this->assertSame('center', $m['textAlign']);
                // P-481: this used to measure the spread of ALL the buttons, which only held while `grid-auto-rows: 1fr` made every row as high as the
                // tallest of the grid - the very equality between rows P-481 removed. What P-469 cured is a ragged ROW, and that is measured now: per row.
                $this->assertLessThanOrEqual(8, $m['rowSpread'], 'P-481: a row of buttons is not ragged: '.implode(',', $m['heights']));
                $this->assertGreaterThanOrEqual(64, min($m['heights']));
                $this->assertFalse($m['filterOpen'], 'the filter stays closed - an open one pushes the products down a screen');
                $this->assertGreaterThan(0, $m['summarySaturation'], 'the closed line is tinted, not white on white');
                $this->assertLessThanOrEqual($width === 375 ? 34 : 40, $m['summaryHeight'], 'and still one line');
                $this->assertSame('1px 1px 1px 1px', $m['sides'], 'a cell of the price table is boxed on every side, as production\'s table-bordered');
                $this->assertSame('1px 1px 1px 1px', $m['priceSides']);
                $this->assertLessThanOrEqual($width, $m['scroll']);
            });
        }
    }

    /**
     * P-469, returned by the owner 25.10: the screenshot that asked for lines was the TILE's price list, not the table of
     * the product page - it says "за 2* дні" (sites.card.days, the unit spelled out by P-474 on 26.10), the table says "за 2 доби*". Not one of the five `.rent-prices`
     * rules drew a line, so the rates read as one grey mass. Measured where the tile still lives after P-470 made the
     * category a list of rows: the search. The last row carries none - a line under the last is a line to nothing.
     */
    public function test_the_rows_of_the_tiles_price_list_are_parted_by_a_line_and_the_last_one_is_not(): void
    {
        $this->page();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $browser->visit('http://'.config('sites.prokat.host').':8000/search/?query='.rawurlencode('Намет'))
                ->assertPresent('.rent-prices dl');
            $m = $browser->script(<<<'JS'
                const dl = document.querySelector('.rent-prices dl');
                const read = (el) => { const s = getComputedStyle(el); return s.borderBottomWidth + ' ' + s.borderBottomColor; };
                return {
                    rows: dl.querySelectorAll('dt').length,
                    terms: [...dl.querySelectorAll('dt')].map(read),
                    values: [...dl.querySelectorAll('dd')].map(read),
                };
            JS)[0];

            fwrite(STDERR, "\nP-469 tile price list: rows {$m['rows']}; terms ".implode(' | ', $m['terms']).'; values '.implode(' | ', $m['values'])."\n");

            $this->assertSame(3, $m['rows'], 'P-474: the tile prints the three rates the owner asked for (2, 5, 10)');
            foreach ([$m['terms'], $m['values']] as $column) {
                foreach (array_slice($column, 0, -1) as $i => $cell) {
                    $this->assertSame('1px rgb(220, 229, 217)', $cell, "row {$i} is parted from the next by a line");
                }
                // the colour of a border of width 0 is `currentColor`, and the term and the value are coloured differently: the WIDTH is the claim.
                $this->assertStringStartsWith('0px ', end($column), 'the last row has none');
            }
        });
    }

    /**
     * P-474, owner's reopening 26.10: the labels name the unit now ("за 10 днів"), and the tile's column is the narrow place where that
     * could wrap. The card asked for pixels, so this asks Chrome: does the longest label still sit on ONE line, and does the list stay
     * inside its box. Measured where the tile lives after P-470 - the search - at the narrow grid column and at a phone's width.
     */
    public function test_the_tiles_rate_labels_hold_one_line_each_with_the_unit_spelled_out(): void
    {
        $this->page();

        $this->browse(function (Browser $browser) {
            foreach ([[1280, 900], [440, 900]] as [$width, $height]) {
                $this->viewport($browser, $width, $height);
                $browser->visit('http://'.config('sites.prokat.host').':8000/search/?query='.rawurlencode('Намет'))
                    ->assertPresent('.rent-prices dl');
                // The LINE BOXES of the text, not the height of the box: the rows of this list carry a border and a padding
                // (P-469), so a box 4 px taller than a line says nothing about wrapping. A range over the text yields one
                // rect per line fragment, which is the question this card asks.
                $m = $browser->script(<<<'JS'
                    const dl = document.querySelector('.rent-prices dl');
                    const terms = [...dl.querySelectorAll('dt')];
                    const lines = (el) => { const r = document.createRange(); r.selectNodeContents(el); return r.getClientRects().length; };
                    return {
                        tile: Math.round(dl.closest('li').getBoundingClientRect().width),
                        list: Math.round(dl.getBoundingClientRect().width),
                        lines: terms.map(lines),
                        widths: terms.map(t => Math.round(t.getBoundingClientRect().width)),
                        texts: terms.map(t => t.textContent.trim()),
                        overflow: Math.round(dl.scrollWidth - dl.clientWidth),
                    };
                JS)[0];

                fwrite(STDERR, "\nP-474 tile at {$width} px: tile {$m['tile']} px, list {$m['list']} px, labels ".implode(' | ', $m['texts']).', line boxes '.implode(' ', $m['lines']).', label widths '.implode(' ', $m['widths'])." px, overflow {$m['overflow']} px\n");

                $this->assertStringContainsString('днів', implode(' ', $m['texts']), "the unit is on the page at {$width} px, which is what this card is about");
                foreach ($m['lines'] as $i => $boxes) {
                    $this->assertSame(1, $boxes, "\"{$m['texts'][$i]}\" sits on one line at {$width} px");
                }
                $this->assertLessThanOrEqual(0, $m['overflow'], "the rate list stays inside its box at {$width} px");
                $browser->screenshot("p474-tile-{$width}");
            }
        });
    }
}
