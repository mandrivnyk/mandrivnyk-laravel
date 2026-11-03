<?php

namespace Tests\Browser;

use App\Modules\Customers\Models\CustomerAccount;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-433 in a real Chrome at 375 px: a guest SEES the way in on a catalogue page; after a real sign-in through the
 * form the buyer, on a catalogue page, sees his name (the way to the cabinet) and the way out, both drawn, inside the
 * window and on top; the way out, pressed there, signs him out (the token of a page that had no session of its own).
 * P-626: the cart wears the SOLAR theme from that card on, as the home, the category and the product
 * already do, so the page read here for the STOREFRONT's frame is `/account/login/` - one that still
 * wears it and needs no fixture. The frame is leaving the site page by page; when the last one goes,
 * these claims go with it rather than being pointed at a fourth page.
 */
class AccountInTheHeaderTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    /** @return list<array> per link/button of the account nav: label, width, height, left, right, top, bottom, on top, visibility, display */
    private function seen(Browser $browser): array
    {
        return $browser->script(<<<'JS'
            return Array.from(document.querySelectorAll('body > header nav[aria-label="account"] a, body > header nav[aria-label="account"] button')).map(e => {
                const r = e.getBoundingClientRect();
                const top = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
                return [e.textContent.trim(), r.width, r.height, r.left, r.right, r.top, r.bottom, top === e || e.contains(top), getComputedStyle(e).visibility, getComputedStyle(e).display, document.documentElement.scrollWidth, window.innerWidth, window.innerHeight];
            });
        JS)[0];
    }

    private function assertReachable(array $seen, array $labels): void
    {
        $this->assertSame($labels, array_column($seen, 0));
        foreach ($seen as [$label, $w, $h, $left, $right, $top, $bottom, $onTop, $visibility, $display, $pageWidth, $viewport, $height]) {
            $this->assertSame(375, $viewport);
            $this->assertLessThanOrEqual($viewport, $pageWidth, 'the page slides sideways');
            $this->assertGreaterThan(0, $w, "{$label} has no width");
            $this->assertGreaterThan(0, $h, "{$label} has no height");
            $this->assertGreaterThanOrEqual(0, $left);
            $this->assertLessThanOrEqual($viewport, $right, "{$label} sticks out on the right");
            $this->assertGreaterThanOrEqual(0, $top);
            $this->assertLessThanOrEqual($height, $bottom, "{$label} is below the first screen");
            $this->assertTrue($onTop, "{$label} is covered by something else");
            $this->assertSame('visible', $visibility);
            $this->assertNotSame('none', $display);
        }
    }

    public function test_at_375_px_the_guest_sees_the_way_in_and_the_signed_in_buyer_the_cabinet_and_the_way_out(): void
    {
        $this->category('hdr');
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => 'orest-hdr@example.com', 'password' => 'long-enough-1']);
        $account->markEmailAsVerified();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 375, 812);
            $browser->visit(self::ORIGIN.'/')->driver->manage()->deleteAllCookies();

            $browser->visit(self::ORIGIN.'/account/login/');
            $this->assertReachable($this->seen($browser), ['Вхід']);
            $browser->screenshot('account-in-the-header-guest-375');

            $browser->clickLink('Вхід')->waitForLocation('/account/login/')
                ->type('#account-email', 'orest-hdr@example.com')->type('#account-password', 'long-enough-1')
                ->press('Увійти')->waitForText('Вітаємо, Орест!');

            // P-626: the one signed in is read on a page that is neither the sign-in (it sends him away) nor
            // his cabinet - the cabinet has a way out of its own, so the header's is deliberately absent
            // there (P-424). `/favourites/` is an ordinary page of the storefront frame.
            $browser->visit(self::ORIGIN.'/favourites/');
            $this->assertReachable($this->seen($browser), ['Орест', 'Вийти']);
            $browser->screenshot('account-in-the-header-signed-in-375');

            $browser->press('Вийти')->waitForLocation('/');
            // P-619: the way out lands on the home page, which is the SOLAR theme now; what is measured
            // here is the storefront's own header, so the buyer is followed back to a page that wears it.
            $browser->visit(self::ORIGIN.'/account/login/');
            $this->assertReachable($this->seen($browser), ['Вхід']);
        });
    }
}
