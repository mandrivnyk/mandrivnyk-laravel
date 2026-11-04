<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-561: the comparison of a section's subcategories stands under the list of products and above the price table. The feature test
 * reads the markup order; this asks a real Chrome at 375 px where the three blocks LAND, i.e. that nothing in the stylesheet
 * reorders them (flex `order`, grid placement) - the screenshot is the evidence for the eye, the numbers are the evidence for the test.
 */
class ComparisonUnderTheListTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function priced(string $slug, $category): void
    {
        $product = $this->product($slug);
        $category->products()->attach($product->id, ['sort' => 0]);
        $product->update(['catalogue_category_id' => $category->id]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 25, 'tier_count' => 7]);
        foreach ([1 => 150, 2 => 200, 3 => 250] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    public function test_at_375_px_the_list_comes_first_then_the_comparison_then_the_price_table(): void
    {
        $bags = $this->category('p561-bags', uk: 'Прокат спальників');
        $bags->update(['legacy_id' => 42]);
        $sub = $this->category('p561-summer', uk: 'Літні');
        $sub->update(['legacy_id' => 104, 'parent_id' => $bags->id]);
        foreach (range(1, 4) as $n) {
            $this->priced("p561-bag-{$n}", $bags);
        }
        $this->priced('p561-summer-a', $sub);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit('http://'.config('sites.prokat.host').':8000/category/p561-bags/')->assertPresent('#seo-compare-title');
            $m = $browser->script(<<<'JS'
                const top = s => { const e = document.querySelector(s); return e ? Math.round(e.getBoundingClientRect().top + window.scrollY) : null; };
                const bottom = s => { const e = document.querySelector(s); return e ? Math.round(e.getBoundingClientRect().bottom + window.scrollY) : null; };
                return [{
                    intro: top('#seo-intro-title'), chips: top('nav.ct-chips'), list: top('#product-list'), listEnd: bottom('#product-list'),
                    compare: top('#seo-compare-title'), prices: top('.rental-price-table'), support: top('#seo-support-title'), faq: top('#seo-faq-title'),
                    scroll: document.documentElement.scrollWidth,
                }];
            JS)[0][0];
            $browser->scrollIntoView('#seo-compare-title')->screenshot('p561-comparison-under-the-list-375');

            fwrite(STDERR, "\nP-561 at 375 px, top of each block in page pixels: ".json_encode($m)."\n");
            foreach ($m as $name => $value) {
                $this->assertNotNull($value, "{$name} is on the page");
            }
            // P-620 (04.11): the children of a section are the design's CHIPS now - the grid of photo
            // buttons this used to measure against is gone. The claim is the same claim: the way to a
            // child comes after the intro and before the list.
            $this->assertLessThan($m['chips'], $m['intro']);
            $this->assertLessThan($m['list'], $m['chips']);
            $this->assertLessThanOrEqual($m['compare'], $m['listEnd'], 'the comparison starts below the end of the list');
            $this->assertLessThan($m['prices'], $m['compare']);
            $this->assertLessThan($m['support'], $m['prices']);
            $this->assertLessThan($m['faq'], $m['support']);
            $this->assertLessThanOrEqual(375, $m['scroll'], 'and the page does not slide sideways');
        });
    }
}
