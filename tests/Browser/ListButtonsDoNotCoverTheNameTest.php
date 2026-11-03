<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-595: the buttons of the guest lists do not lie over the name of the thing.
 *
 * The defect P-591/592 left: both buttons asked for the card's top-right corner, so they lay over the heading AND
 * over each other. A stylesheet can be read, but «is anything covering this text» is a question only a browser can
 * answer - and the honest way to ask it is `elementFromPoint` at the middle of the heading, not a comparison of
 * rectangles, which says nothing about what is painted on top.
 */
class ListButtonsDoNotCoverTheNameTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const NAME = 'Намет тримісний з дуже довгою назвою для перевірки P-595';

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    private function rentable(string $slug, string $uk): CatalogueProduct
    {
        $product = $this->product($slug, uk: $uk);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        for ($day = 1; $day <= 3; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }

        return $product;
    }

    /**
     * What is painted over the name, and whether the buttons keep out of each other's way.
     *
     * @param  string  $nameSelector  the node that holds the thing's name
     */
    private const READ = <<<'JS'
        const name = document.querySelector(arguments[0]);
        const box = name.getBoundingClientRect();
        const at = (x, y) => {
            const hit = document.elementFromPoint(x, y);
            return hit === null ? 'nothing' : (name.contains(hit) || hit.contains(name) ? 'the name' : (hit.className || hit.tagName));
        };
        const buttons = [].map.call(document.querySelectorAll('[data-list-toggle]'), b => b.getBoundingClientRect());
        let overlap = false;
        for (let i = 0; i < buttons.length; i++) {
            for (let j = i + 1; j < buttons.length; j++) {
                const a = buttons[i], b = buttons[j];
                if (a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom) { overlap = true; }
            }
        }
        return [{
            text: name.textContent.trim(),
            clipped: name.scrollWidth > name.clientWidth + 1,
            // Three points across the name: its middle and a little in from each end.
            over: [at(box.left + box.width / 2, box.top + box.height / 2), at(box.left + 4, box.top + 4), at(box.right - 4, box.top + 4)],
            buttons: buttons.length,
            overlap,
            pressed: [].map.call(document.querySelectorAll('[data-list-toggle]'), b => b.getAttribute('aria-pressed')),
            reachable: [].every.call(document.querySelectorAll('[data-list-toggle]'), b => { b.focus(); return document.activeElement === b && b.checkVisibility(); }),
        }];
    JS;

    /** @param array{text: string, clipped: bool, over: list<string>, buttons: int, overlap: bool} $seen */
    private function assertNameIsClear(array $seen, int $buttons, string $where): void
    {
        $this->assertSame(self::NAME, $seen['text'], "{$where}: the whole name is printed");
        $this->assertFalse($seen['clipped'], "{$where}: the name is cut off inside its own box");
        $this->assertSame(['the name', 'the name', 'the name'], $seen['over'], "{$where}: something is painted over the name");
        $this->assertSame($buttons, $seen['buttons'], "{$where}: both buttons of the lists are there");
        $this->assertFalse($seen['overlap'], "{$where}: the buttons lie on each other");
        $this->assertTrue($seen['reachable'], "{$where}: every button takes the focus and is seen while it has it");
    }

    public function test_on_a_tile_of_a_listing_the_name_is_clear_on_a_wide_screen_and_on_a_phone(): void
    {
        $this->rentable('p595-tile', self::NAME);

        $this->browse(function (Browser $browser) {
            foreach ([1280, 375] as $width) {
                $this->viewport($browser, $width, 900);
                // The search page prints the TILE card (partials/product-card), the one the owner's screenshot shows.
                $browser->visit($this->origin().'/search/?query='.rawurlencode('Намет тримісний'))->pause(300);
                $browser->assertPresent('.products > li .card-lists');

                $seen = $browser->driver->executeScript(self::READ, ['.products > li a span'])[0];
                $this->assertNameIsClear($seen, 2, "tile at {$width}");
                $this->assertSame(['false', 'false'], $seen['pressed'], 'and neither is pressed to begin with');

                $browser->screenshot("p595-tile-{$width}");
            }
        });
    }

    public function test_in_a_category_row_the_name_is_clear_too(): void
    {
        $product = $this->rentable('p595-row', self::NAME);
        $category = $this->category('p595-cat');
        $category->products()->attach($product->id, ['sort' => 0]);
        CatalogueProduct::whereKey($product->id)->update(['catalogue_category_id' => $category->id]);

        $this->browse(function (Browser $browser) {
            foreach ([1280, 375] as $width) {
                $this->viewport($browser, $width, 900);
                $browser->visit($this->origin().'/category/p595-cat/')->pause(300);

                // P-620: the row of a category page now stands under a long solar intro, so at 375 px it begins
                // below the fold - and `elementFromPoint` answers null outside the window, which would read as
                // «something is painted over the name». The name is brought into view first; the claim is unchanged.
                $browser->scrollIntoView('.product-rows .products > li > a span')->pause(100);

                $seen = $browser->driver->executeScript(self::READ, ['.product-rows .products > li > a span'])[0];
                $this->assertNameIsClear($seen, 2, "row at {$width}");

                $browser->screenshot("p595-row-{$width}");
            }
        });
    }

    /** The point of the strip: the buttons still work, and pressing one still says so (P-591 is not undone). */
    public function test_the_buttons_in_their_strip_still_switch(): void
    {
        $this->rentable('p595-switch', self::NAME);

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $browser->visit($this->origin().'/search/?query='.rawurlencode('Намет тримісний'));
            $browser->driver->manage()->deleteAllCookies();
            $browser->visit($this->origin().'/search/?query='.rawurlencode('Намет тримісний'))->pause(300);

            $browser->script('document.querySelector(\'[data-list-toggle="compare"]\').click();');
            $browser->pause(300);

            $after = $browser->driver->executeScript(self::READ, ['.products > li a span'])[0];
            $this->assertSame(['false', 'true'], $after['pressed'], 'the one pressed is the one that was clicked');
            $this->assertNameIsClear($after, 2, 'after a press');
            $this->assertSame('1', $browser->driver->executeScript('return document.querySelector(\'[data-bar-node="compare"] [data-bar-count]\').textContent;'));
        });
    }
}
