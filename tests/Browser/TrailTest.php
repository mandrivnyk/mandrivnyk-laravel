<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-458: the trail above the title, in a real Chrome. tests/Feature/Sites/VisibleTrailTest proves WHAT it lists (the same links as the
 * BreadcrumbList); what only a browser can say is how much room it takes. On a phone the claim is the owner's from P-450/P-451: the first price
 * stays on the first 812 px screen (ProductCardTest keeps that claim, with 28 photos), so the trail must be one short row, and here it is
 * measured in the very page it is on - the same page with the trail hidden by a style and the title's own margin of 18 px put back (the trail shortens it: the margin pays for most of the row), the difference in pixels.
 */
class TrailTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function tree(): void
    {
        $top = $this->category('p458-top', uk: 'Прокат туристичного спорядження');
        $middle = $this->category('p458-middle', uk: 'Прокат наметів');
        $middle->update(['parent_id' => $top->id]);
        $leaf = $this->category('p458-leaf', uk: '3-м намети');
        $leaf->update(['parent_id' => $middle->id]);
        $product = $this->product('p458-tent', uk: 'Прокат тримісного намету Terra Incognita Alfa 3+1');
        $product->categories()->attach($leaf->id);
        $product->update(['catalogue_category_id' => $leaf->id]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
    }

    private function at8000(string $path): string
    {
        return 'http://'.config('sites.prokat.host').':8000'.$path;
    }

    /** What the trail shows: the texts of the items that are really drawn (not display:none), the row's height, and the page width. */
    private const READ = <<<'JS'
        const nav = document.querySelector('nav.trail');
        const shown = [...nav.querySelectorAll('li')].filter(li => li.getBoundingClientRect().height > 0);
        const cell = document.querySelector('.tariff td');
        return [{
            shown: shown.map(li => li.textContent.trim()),
            links: [...nav.querySelectorAll('li a')].filter(a => a.getBoundingClientRect().height > 0).map(a => a.getAttribute('href')),
            height: Math.round(nav.getBoundingClientRect().height),
            rows: new Set(shown.map(li => Math.round(li.getBoundingClientRect().top))).size,
            scroll: document.documentElement.scrollWidth,
            priceBottom: cell ? Math.round(cell.getBoundingClientRect().bottom + window.scrollY) : null,
        }];
    JS;

    public function test_on_a_phone_the_trail_is_one_row_that_goes_one_level_up_and_costs_a_few_pixels(): void
    {
        $this->tree();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);

            $browser->visit($this->at8000('/product/p458-tent/'))->assertPresent('nav.trail');
            $product = $browser->script(self::READ)[0][0];
            $browser->screenshot('p458-trail-product-375');
            $browser->script("const s = document.createElement('style'); s.id = 'p458-bare'; s.textContent = 'nav.trail{display:none!important}nav.trail+h1{margin-top:18px!important}'; document.head.appendChild(s);");
            $bare = $browser->script(self::READ)[0][0];

            $browser->visit($this->at8000('/category/p458-leaf/'))->assertPresent('nav.trail');
            $category = $browser->script(self::READ)[0][0];
            $browser->screenshot('p458-trail-category-375');

            fwrite(STDERR, sprintf("\nP-458 at 375 px: the trail is %d px high; the price bottom %d px with it, %d without: it costs %d px. Shown: %s\n", $product['height'], $product['priceBottom'], $bare['priceBottom'], $product['priceBottom'] - $bare['priceBottom'], json_encode($product['shown'], JSON_UNESCAPED_UNICODE)));

            $this->assertSame(['3-м намети'], $product['shown'], 'a phone shows the link one level up, the category the product is in - P-651 moved that from :nth-last-child(2) to :last-child, and the row is the same one');
            $this->assertSame(['/category/p458-leaf/'], $product['links']);
            $this->assertSame(['Прокат наметів'], $category['shown'], 'on a category it is the parent');
            $this->assertSame(['/category/p458-middle/'], $category['links']);
            $this->assertSame(1, $product['rows'], 'one row, however long the names');
            $this->assertLessThanOrEqual(375, $product['scroll'], 'the page does not slide sideways');
            $this->assertLessThanOrEqual(4, $product['priceBottom'] - $bare['priceBottom'], 'the trail pushes the price down by 4 px at the most (the margin of 18 px above the title pays for most of the row)');
        });
    }

    /** P-651: the page itself is gone from the visible trail, so the wide row ends at the category it is in. */
    public function test_on_a_wide_screen_the_chain_is_one_row_and_ends_before_the_page_itself(): void
    {
        $this->tree();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);

            $browser->visit($this->at8000('/product/p458-tent/'))->assertPresent('nav.trail');
            $product = $browser->script(self::READ)[0][0];
            $browser->screenshot('p458-trail-product-1280');
            $browser->visit($this->at8000('/category/p458-leaf/'))->assertPresent('nav.trail');
            $category = $browser->script(self::READ)[0][0];

            $this->assertSame(['Головна', 'Прокат туристичного спорядження', 'Прокат наметів', '3-м намети'], $product['shown'], 'P-651: the name of the product is said by the H1, not twice');
            $this->assertSame(['/', '/category/p458-top/', '/category/p458-middle/', '/category/p458-leaf/'], $product['links'], 'every visible crumb is a link now');
            $this->assertSame(['Головна', 'Прокат туристичного спорядження', 'Прокат наметів'], $category['shown'], 'and on a category the chain ends at its parent');
            $this->assertSame(1, $product['rows'], 'one row');
            $this->assertSame(1, $category['rows'], 'a chain of ordinary names is one row');
        });
    }
}
