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
