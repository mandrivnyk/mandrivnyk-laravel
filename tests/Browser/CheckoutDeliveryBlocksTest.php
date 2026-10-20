<?php

namespace Tests\Browser;

use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-395, the third debt: on the delivery step of the checkout the block of the way NOT chosen is hidden by the
 * stylesheet alone, with `:has` rules. tests/Feature/Sites/CheckoutInfoblocksTest::test_the_stylesheet_hides_only_the_block_of_the_other_way
 * READS storefront.css and says the rules are there. Here the way is chosen with a real click and the page is
 * asked which block it SHOWS: "present in the markup" is not the question, "displayed" is.
 *
 * The visitor's own path is walked: the product page, the calculator's dates, "add to cart", the contacts, then
 * the delivery step. The dates are set on the calculator's two fields (a native date input cannot be typed
 * into the same way in every locale); everything after is a click or a submit.
 */
class CheckoutDeliveryBlocksTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    private const PICKUP = '[data-info="pickup"]';

    private const DELIVERY = '[data-info="delivery"]';

    private function reachTheDeliveryStep(Browser $browser): void
    {
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $product = $this->product('db-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);

        $browser->visit(self::ORIGIN.'/product/db-tent/')
            ->waitFor('[data-cart-add] button');
        $browser->script("document.querySelector('[data-calculator] [name=from]').value = '2031-07-12'; document.querySelector('[data-calculator] [name=to]').value = '2031-07-15';");
        $browser->click('[data-cart-add] button')
            ->waitForLocation('/cart/')
            ->visit(self::ORIGIN.'/checkout/')
            ->type('name', 'Тест Покупець')
            ->type('phone', '+38 (050) 123-45-67')
            ->press('button[type=submit]')
            ->waitForLocation('/checkout/delivery/');
    }

    /** True / false for "the browser shows it"; fails when the block is not in the page at all. */
    private function shown(Browser $browser, string $selector): bool
    {
        $browser->assertPresent($selector);

        return $browser->element($selector)->isDisplayed();
    }

    public function test_the_block_of_the_chosen_way_is_shown_and_the_other_is_not(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $this->reachTheDeliveryStep($browser);

            $browser->radio('method', 'pickup');
            $this->assertTrue($this->shown($browser, self::PICKUP), 'pickup chosen: the pickup block must be shown');
            $this->assertFalse($this->shown($browser, self::DELIVERY), 'pickup chosen: the delivery block must be hidden');
            $browser->screenshot('checkout-delivery-pickup');

            foreach (['nova_poshta', 'address'] as $way) {
                $browser->radio('method', $way);
                $this->assertTrue($this->shown($browser, self::DELIVERY), "{$way} chosen: the delivery block must be shown");
                $this->assertFalse($this->shown($browser, self::PICKUP), "{$way} chosen: the pickup block must be hidden");
                $browser->screenshot("checkout-delivery-{$way}");
            }
        });
    }

    /**
     * P-398: the fields of a way not chosen are not DISPLAYED (they stay in the markup: without :has everything shows).
     */
    public function test_only_the_fields_of_the_chosen_way_are_shown(): void
    {
        $nova = ['#checkout-city', '#checkout-branch-name', '#checkout-branch-address'];
        $address = ['#checkout-address'];

        $this->browse(function (Browser $browser) use ($nova, $address) {
            $this->viewport($browser, 1280, 900);
            $this->reachTheDeliveryStep($browser);

            $expect = ['pickup' => [[], [...$nova, ...$address]], 'nova_poshta' => [$nova, $address], 'address' => [$address, $nova]];
            foreach ($expect as $way => [$shown, $hidden]) {
                $browser->radio('method', $way);
                foreach ($shown as $field) {
                    $this->assertTrue($this->shown($browser, $field), "{$way} chosen: {$field} must be shown");
                }
                foreach ($hidden as $field) {
                    $this->assertFalse($this->shown($browser, $field), "{$way} chosen: {$field} must be hidden");
                }
                $browser->screenshot("checkout-delivery-fields-{$way}");
            }
        });
    }

    /**
     * P-402: the sentence "fill the fields of the chosen way" is the caption of the fields, so it is not DISPLAYED
     * when the pickup (no fields) is chosen; it stays in the markup (without :has everything shows, it is true there).
     */
    public function test_the_caption_of_the_fields_is_shown_only_where_there_are_fields(): void
    {
        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 900);
            $this->reachTheDeliveryStep($browser);

            $hint = '[data-hint="fields"]';
            $expect = ['pickup' => false, 'nova_poshta' => true, 'address' => true];
            foreach ($expect as $way => $visible) {
                $browser->radio('method', $way);
                $this->assertSame($visible, $this->shown($browser, $hint), "{$way} chosen: the caption must ".($visible ? 'be shown' : 'be hidden'));
                $browser->screenshot("checkout-delivery-caption-{$way}");
            }
        });
    }
}
