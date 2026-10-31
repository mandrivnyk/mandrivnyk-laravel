<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-395, the first debt: tests/Feature/Sites/RentalPriceTableTest::test_the_ninth_column_fits_a_narrow_screen_by_scrolling_the_box_not_the_page
 * READS storefront.css and says the rule is there. Here the page is opened at 375 px in a real Chrome and
 * asked what it measures: the page itself must not slide sideways, and the box around the nine-column table
 * must be the one that scrolls.
 */
class NarrowStorefrontTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function categoryWithPricedProducts(string $slug, int $count): CatalogueCategory
    {
        $category = $this->category($slug);

        foreach (range(1, $count) as $i) {
            $product = $this->product(sprintf('%s-m%02d', $slug, $i), uk: "Назва {$slug} {$i}");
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
     * P-562: this scenario used to demand that the box SCROLLS at 375 px (the table was 800 px wide). The owner chose
     * otherwise on 29.10: a phone shows the name and the days 2, 5 and 7, so nothing is left to scroll. The hidden
     * columns stay in the markup (RentalPriceTableTest), hidden by style only.
     */
    public function test_at_375_px_the_price_table_shows_the_name_and_days_2_5_7_and_does_not_slide(): void
    {
        $this->categoryWithPricedProducts('narrow', 12);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit('http://'.config('sites.prokat.host').':8000/category/narrow/')
                ->assertPresent('.rental-price-table__scroll');

            [[$pageWidth, $viewport, $boxScroll, $boxClient, $tableWidth, $shown, $total]] = $browser->script(<<<'JS'
                const box = document.querySelector('.rental-price-table__scroll');
                const table = box.querySelector('table');
                const cells = [...table.querySelectorAll('thead tr:first-child th')];
                return [
                    document.documentElement.scrollWidth,
                    window.innerWidth,
                    box.scrollWidth,
                    box.clientWidth,
                    table.getBoundingClientRect().width,
                    cells.filter(c => getComputedStyle(c).display !== 'none').map(c => c.textContent.trim()),
                    cells.length,
                ];
            JS);

            $browser->scrollIntoView('.rental-price-table__scroll')->screenshot('narrow-storefront-price-table');

            $this->assertSame(375, $viewport, 'the window really is 375 px wide, so the rest means what it says');
            $this->assertLessThanOrEqual($viewport, $pageWidth, "the page slides sideways: it is {$pageWidth} px wide in a {$viewport} px window");
            $this->assertLessThanOrEqual($viewport, $tableWidth, "the table is {$tableWidth} px in a {$viewport} px window");
            $this->assertLessThanOrEqual($boxClient, $boxScroll, "the box still scrolls: scrollWidth {$boxScroll}, clientWidth {$boxClient}");
            $this->assertSame(9, $total, 'all nine header cells are still in the DOM');
            $this->assertSame(['Найменування', 'за 2 доби*', 'за 5 діб', 'за 7 діб'], $shown);
        });
    }

    /**
     * P-577 (the card's own recommendation taken 01.11, under «роби без мене»): the price table hides its «Застава»
     * column on a phone - and what it hides is a DUPLICATE, not the number. The same screen prints every product's
     * deposit in its own row, in the storefront's one deposit text (P-477, P-492). Four numeric columns at 375 px
     * would be tight; nothing is lost by leaving the ninth one hidden.
     *
     * This is the half of P-562's measurement that was never taken: that test counted the columns, and the open
     * question it left was whether the deposit can still be READ on that screen. It can.
     */
    public function test_at_375_px_the_hidden_deposit_column_hides_nothing_the_row_does_not_say(): void
    {
        // Five, not three: the table is built only from `minimum_products` (4) up - below that there is no table at all
        // (RentalPriceTable::build() answers null), and this test would be measuring an empty page.
        $category = $this->categoryWithPricedProducts('p577', 5);
        foreach ($category->products()->get() as $product) {
            $product->update(['deposit_amount' => 1900]);
        }

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit('http://'.config('sites.prokat.host').':8000/category/p577/')
                ->assertPresent('.rental-price-table__scroll')
                ->assertPresent('.deposit');

            [[$all, $shown, $sums]] = $browser->script(<<<'JS'
                const cells = [...document.querySelectorAll('.rental-price-table__table thead tr:first-child th')];
                return [
                    cells.map(c => c.textContent.trim()),
                    cells.filter(c => getComputedStyle(c).display !== 'none').map(c => c.textContent.trim()),
                    [...document.querySelectorAll('.product-rows .products > li .deposit .deposit__sum')]
                        .filter(s => s.getBoundingClientRect().height > 0).map(s => s.textContent.trim()),
                ];
            JS);

            $browser->scrollIntoView('.rental-price-table__scroll')->screenshot('p577-deposit-column-375');

            $deposit = __('sites.price_table.deposit');
            $this->assertContains($deposit, $all, 'the column is in the table');
            $this->assertNotContains($deposit, $shown, 'and hidden at 375 px, as P-562 left it');
            $this->assertCount(5, $sums, 'every product of the page says its deposit in its own row, on this same screen');
            foreach ($sums as $sum) {
                $this->assertMatchesRegularExpression('/900/u', $sum, 'and says a number, not a dash: '.$sum);
            }
        });
    }

    public function test_at_1280_px_all_seven_day_columns_and_the_deposit_are_shown(): void
    {
        $this->categoryWithPricedProducts('wide', 5);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $browser->visit('http://'.config('sites.prokat.host').':8000/category/wide/')
                ->assertPresent('.rental-price-table__scroll');

            [[$visible, $total]] = $browser->script(<<<'JS'
                const cells = [...document.querySelectorAll('.rental-price-table__table thead tr:first-child th')];
                return [cells.filter(c => getComputedStyle(c).display !== 'none').length, cells.length];
            JS);

            $browser->scrollIntoView('.rental-price-table__scroll')->screenshot('wide-storefront-price-table');

            $this->assertSame(9, $total);
            $this->assertSame(9, $visible, 'on a wide screen nothing is hidden');
        });
    }

    /**
     * P-480: the comparison table of tents is five columns wide (min-width 560 px), so at 375 px the box around it is what
     * slides, as on production, and the page does not.
     */
    public function test_at_375_px_the_comparison_table_scrolls_inside_its_box_and_the_page_stays_put(): void
    {
        $tents = $this->category('tents-narrow');
        $tents->update(['legacy_id' => 40]);
        $sub = $this->category('two-narrow', uk: '2-м намети');
        $sub->update(['legacy_id' => 115, 'parent_id' => $tents->id]);
        foreach ([1 => 150, 2 => 800] as $n => $day) {
            $product = $this->product("two-narrow-{$n}");
            $sub->products()->attach($product->id, ['sort' => $n]);
            $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 7]);
            $tariff->tiers()->create(['day' => 1, 'price' => $day]);
            $tariff->tiers()->create(['day' => 2, 'price' => $day + 100]);
        }

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit('http://'.config('sites.prokat.host').':8000/category/tents-narrow/')
                ->assertPresent('.seo-hub__scroll .seo-hub__table');

            [[$pageWidth, $viewport, $boxScroll, $boxClient, $overflowX]] = $browser->script(<<<'JS'
                const box = document.querySelector('.seo-hub__scroll');
                return [
                    document.documentElement.scrollWidth,
                    window.innerWidth,
                    box.scrollWidth,
                    box.clientWidth,
                    getComputedStyle(box).overflowX,
                ];
            JS);

            $browser->scrollIntoView('.seo-hub__scroll')->screenshot('narrow-storefront-comparison');

            $this->assertSame(375, $viewport);
            $this->assertLessThanOrEqual($viewport, $pageWidth, "the page slides sideways: it is {$pageWidth} px wide in a {$viewport} px window");
            $this->assertGreaterThan($boxClient, $boxScroll, "the comparison box does not scroll: scrollWidth {$boxScroll}, clientWidth {$boxClient}");
            $this->assertContains($overflowX, ['auto', 'scroll']);
        });
    }
}
