<?php

namespace Tests\Browser;

use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-421: on a product page at 375 px the phone, Viber and Telegram links of the header are REACHABLE - drawn,
 * inside the window, and on top (the element under the middle of each is the link itself), with the page not
 * sliding sideways. The Feature test holds that the links are in the markup of every view; only a real Chrome
 * can say they are seen.
 */
class ContactsInTheHeaderTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    public function test_at_375_px_the_three_contact_links_of_the_header_are_visible_on_a_product_page(): void
    {
        $category = $this->category('contacts-cat');
        $product = $this->product('contacts-tent');
        $category->products()->attach($product->id, ['sort' => 0]);
        $product->update(['catalogue_category_id' => $category->id]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => $day * 100]);
        }

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit('http://'.config('sites.prokat.host').':8000/product/contacts-tent/')
                ->assertPresent('> header nav[aria-label="contacts"]');

            $seen = $browser->script(<<<'JS'
                return Array.from(document.querySelectorAll('body > header nav[aria-label="contacts"] a')).map(a => {
                    const r = a.getBoundingClientRect();
                    const top = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
                    return [a.getAttribute('href'), r.width, r.height, r.left, r.right, r.top, r.bottom, top === a || a.contains(top), getComputedStyle(a).visibility, getComputedStyle(a).display];
                }).concat([[document.documentElement.scrollWidth, window.innerWidth, window.innerHeight]]);
            JS)[0];

            $browser->screenshot('contacts-in-the-header-375');

            [$pageWidth, $viewport, $height] = array_pop($seen);
            $this->assertSame(375, $viewport, 'the window really is 375 px wide');
            $this->assertLessThanOrEqual($viewport, $pageWidth, 'the page slides sideways');
            $this->assertCount(4, $seen, 'phone, Viber, Telegram and (P-549) WhatsApp');

            foreach ($seen as [$href, $w, $h, $left, $right, $top, $bottom, $onTop, $visibility, $display]) {
                $this->assertGreaterThan(0, $w, "{$href} has no width");
                $this->assertGreaterThan(0, $h, "{$href} has no height");
                $this->assertGreaterThanOrEqual(0, $left, "{$href} sticks out on the left");
                $this->assertLessThanOrEqual($viewport, $right, "{$href} sticks out on the right");
                $this->assertGreaterThanOrEqual(0, $top, "{$href} is above the window");
                $this->assertLessThanOrEqual($height, $bottom, "{$href} is below the first screen");
                $this->assertTrue($onTop, "{$href} is covered by something else");
                $this->assertSame('visible', $visibility);
                $this->assertNotSame('none', $display);
            }
            $this->assertStringStartsWith('tel:', $seen[0][0]);
            $this->assertStringStartsWith('viber://', $seen[1][0]);
            $this->assertStringStartsWith('https://t.me/', $seen[2][0]);
            $this->assertStringStartsWith('https://wa.me/', $seen[3][0]);
        });
    }
}
