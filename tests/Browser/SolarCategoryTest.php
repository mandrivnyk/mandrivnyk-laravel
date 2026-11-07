<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-620: the category page wears the owner's SOLAR design, and the card asks for one thing a test on PHP
 * cannot say: that the page does not slide sideways at 1440, 1024, 768, 390 and 320 px. A stylesheet read
 * from disk proves a RULE is written; only a browser proves the SUM of the rules fits the window.
 *
 * And when it does not fit, the measurement has to say WHAT does not fit - the page width alone sends you
 * reading CSS and guessing. So every element whose right edge is past the window is named, widest first.
 */
class SolarCategoryTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    /** The widths of the card, and the two the design's own breakpoints sit on. */
    private const WIDTHS = [1440, 1100, 1024, 768, 390, 375, 320];

    private function categoryWithProducts(string $slug, int $count): CatalogueCategory
    {
        $category = $this->category($slug, uk: 'Намети', ru: 'Палатки');

        foreach (range(1, $count) as $i) {
            $product = $this->product(sprintf('%s-m%02d', $slug, $i), uk: "Намет туристичний модель {$i}");
            $category->products()->attach($product->id, ['sort' => $i]);
            $product->update(['catalogue_category_id' => $category->id]);

            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 7]);
            foreach (range(1, 7) as $day) {
                $tariff->tiers()->create(['day' => $day, 'price' => $day * 100]);
            }
        }

        return $category;
    }

    /**
     * P-620, the owner's review of 05.11, read the way he read it: he walked the live category at 1440 px and
     * counted 440 of 509 text nodes under 16 px. So the measurement here is a WALK over every element that
     * carries text of its own, not a list of selectors somebody remembered to name - a rule added tomorrow in
     * 12 px is caught by this and by nothing else.
     *
     * Three claims, all of them pixels and all of them his:
     *   - nothing on the page is drawn under 14 px, and the running text is 16;
     *   - the sign that opens a branch of the catalogue is ON the row of its name, at its right end - it used
     *     to be the browser's own marker on a line of its own above the name;
     *   - the big blocks of the page do not touch.
     */
    public function test_the_content_is_read_at_sixteen_the_branch_sign_sits_on_its_row_and_the_blocks_do_not_touch(): void
    {
        $parent = $this->categoryWithProducts('solar-type', 3);
        // A branch to open and a chip to measure: both of them are a CHILD of the section, and without one
        // the page has neither.
        $this->category('solar-type-two', uk: 'Двомісні', ru: 'Двухместные')->update(['parent_id' => $parent->id]);

        $this->browse(function (Browser $browser) {
            foreach ([1440, 375] as $width) {
                $this->viewport($browser, $width, 900);
                $browser->visit('http://'.config('sites.prokat.host').':8000/category/solar-type/');

                [$seen] = $browser->script(<<<'JS'
                    const px = el => Math.round(parseFloat(getComputedStyle(el).fontSize));
                    const small = [];
                    let counted = 0;
                    for (const el of document.querySelectorAll('main *, .ct-sidebar *')) {
                        const own = [...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim() !== '');
                        if (! own) continue;
                        const s = getComputedStyle(el);
                        if (s.display === 'none' || s.visibility === 'hidden') continue;
                        counted++;
                        const size = px(el);
                        // The unit label inside a tariff chip («за добу») is 12 and stays 12: see the
                        // stylesheet - raising it broke two guards the owner's earlier reviews put there.
                        const unit = el.matches('.tariff th[scope="row"]');
                        if (size < 14 && ! unit) {
                            small.push([el.tagName.toLowerCase() + (typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).join('.') : ''), size]);
                        }
                    }

                    // The sign of a branch, against the row of its own name.
                    const branch = document.querySelector('.ct-branch');
                    // P-632 (second review): the name now lives in `.ct-row`, beside the branch's children
                    // rather than around them. The BAND of the row is that element - the link inside it is
                    // its own height and sits centred, three pixels short of the row at both ends - so the
                    // band is read off the row and the right edge off the link, which is what it says.
                    const row = branch.querySelector(':scope > .ct-row').getBoundingClientRect();
                    const name = branch.querySelector(':scope > .ct-row > a').getBoundingClientRect();
                    const sign = branch.querySelector(':scope > details > summary').getBoundingClientRect();

                    // The blocks of the page, in the order they stand, and the gap between each pair.
                    const blocks = [...document.querySelectorAll('main > section, main > div.ct-wide > section, main > details')]
                        .map(e => e.getBoundingClientRect()).filter(r => r.height > 0);
                    const gaps = [];
                    for (let i = 1; i < blocks.length; i++) {
                        gaps.push(Math.round(blocks[i].top - blocks[i - 1].bottom));
                    }

                    return [{
                        counted, small: small.slice(0, 10), smallCount: small.length,
                        nameTop: Math.round(row.top), nameBottom: Math.round(row.bottom),
                        signTop: Math.round(sign.top), signBottom: Math.round(sign.bottom),
                        signRight: Math.round(sign.right), nameRight: Math.round(name.right),
                        signWidth: Math.round(sign.width), signHeight: Math.round(sign.height),
                        gaps,
                        chip: px(document.querySelector('.ct-chips a')),
                        side: px(document.querySelector('.ct-catalog a')),
                        // P-620, option B of the same review: these two are prose and rise to 16; the cards
                        // of the products stay dense, and the unit label of a tariff is what says so.
                        faqSummary: document.querySelector('.sn-faq summary') ? px(document.querySelector('.sn-faq summary')) : null,
                        faqText: document.querySelector('.sn-faq p') ? px(document.querySelector('.sn-faq p')) : null,
                        trail: document.querySelector('.trail') ? px(document.querySelector('.trail')) : null,
                        unit: document.querySelector('.tariff th[scope="row"]') ? px(document.querySelector('.tariff th[scope="row"]')) : null,
                    }];
                JS)[0];

                fwrite(STDERR, "\nP-620 type at {$width} px: ".json_encode($seen, JSON_UNESCAPED_UNICODE)."\n");
                $browser->screenshot("p620-type-{$width}");

                $this->assertGreaterThan(20, $seen['counted'], 'the walk found the text of the page');
                $this->assertSame([], $seen['small'], "text under 14 px at {$width} px");
                $this->assertGreaterThanOrEqual(15, $seen['chip'], 'the chips of the design');
                $this->assertGreaterThanOrEqual(16, $seen['side'], 'the side catalogue');

                // The sign is beside the name, not above it: its band is inside the name's row, and it ends
                // at the right of the row rather than before the name begins.
                $this->assertGreaterThanOrEqual($seen['nameTop'] - 1, $seen['signTop'], "the sign is above the row at {$width} px");
                $this->assertLessThanOrEqual($seen['nameBottom'] + 1, $seen['signBottom'], 'the sign hangs below the row');
                $this->assertGreaterThan(0, $seen['signWidth'], 'the sign is drawn');
                $this->assertGreaterThanOrEqual(40, $seen['signHeight'], 'the sign is a 44 px target');
                $this->assertGreaterThan($seen['nameRight'] - 60, $seen['signRight'], 'the sign stands at the right end of the row');

                // P-620, option B (05.11): the FAQ and the breadcrumbs are read as prose - 16 - while the
                // cards stay as dense as he wants them, which is what the tariff's unit label still says.
                $this->assertSame(16, $seen['trail'], 'the breadcrumbs');
                foreach (['faqSummary', 'faqText'] as $key) {
                    if ($seen[$key] !== null) {
                        $this->assertSame(16, $seen[$key], "the FAQ ({$key})");
                    }
                }
                if ($seen['unit'] !== null) {
                    $this->assertSame(12, $seen['unit'], 'the cards stay compact: the unit of a tariff is not touched');
                }

                // And the blocks of the page stand apart.
                foreach ($seen['gaps'] as $i => $gap) {
                    $this->assertGreaterThanOrEqual(12, $gap, "blocks {$i} and ".($i + 1)." touch at {$width} px");
                }
            }
        });
    }

    public function test_the_category_page_does_not_slide_sideways_at_any_of_the_cards_widths(): void
    {
        $this->categoryWithProducts('solar-cat', 6);

        $this->browse(function (Browser $browser) {
            foreach (self::WIDTHS as $width) {
                $this->viewport($browser, $width, 900);
                $browser->visit('http://'.config('sites.prokat.host').':8000/category/solar-cat/');

                [[$page, $viewport, $wide]] = $browser->script(<<<'JS'
                    const w = window.innerWidth;
                    const over = [];
                    for (const el of document.querySelectorAll('body *')) {
                        const s = getComputedStyle(el);
                        if (s.display === 'none' || s.visibility === 'hidden' || s.position === 'fixed') continue;
                        const r = el.getBoundingClientRect();
                        if (r.width === 0) continue;
                        if (r.right > w + 1 || r.left < -1) {
                            over.push({
                                sel: el.tagName.toLowerCase() + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).join('.') : ''),
                                right: Math.round(r.right),
                                width: Math.round(r.width),
                                clip: s.overflowX,
                            });
                        }
                    }
                    over.sort((a, b) => b.right - a.right);
                    return [document.documentElement.scrollWidth, w, over.slice(0, 8)];
                JS);

                fwrite(STDERR, sprintf(
                    "\nP-620 category at %d px: page %d px%s\n",
                    $width,
                    $page,
                    $wide === [] ? '' : ', past the edge: '.json_encode($wide, JSON_UNESCAPED_UNICODE)
                ));

                $browser->screenshot("p620-category-{$width}");

                $this->assertSame($width, $viewport, "the window really is {$width} px wide");
                $this->assertLessThanOrEqual($viewport, $page, "the page slides sideways at {$width} px: it is {$page} px wide");
            }
        });
    }
}
