<?php

namespace Tests\Browser;

use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-494: the one thing the build cannot answer - that the choice is really on the rental card, that a
 * browser will not send the form without it, and that the size chosen on the page is the size the cart
 * and the confirmation show. The owner's check is exactly this walk.
 */
class RentingPicksTheVariantTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private function origin(): string
    {
        return 'http://'.config('sites.prokat.host').':8000';
    }

    private function bag(): void
    {
        Location::create(['code' => 'p494b', 'name' => 'P494', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $depot = Location::create(['code' => 'p494d', 'name' => 'P494 depot', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $product = $this->product('p494-bag', uk: 'Чохол для 2 пар лиж Travel Extreme Duo');
        $product->update(['tracks_units' => true]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 55, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        $variants = [];
        foreach (['Розмір: 165 см, Колір: BIEGE', 'Розмір: 175 см, Колір: BIEGE'] as $sort => $label) {
            $variant = CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 1000, 'is_available' => true, 'sort' => $sort]);
            $variant->translations()->create(['locale' => 'uk', 'name' => $label]);
            $variants[$sort] = $variant;
        }
        // P-570: the rental choice is the park and nothing else. Each variant is named by a Ready unit, so the
        // visitor really can pick it - without the park there would be no choice at all (that is P-570's intent,
        // and is why the old fixture, which leaned on the new-for-sale variants, stopped rendering the select).
        foreach ($variants as $sort => $variant) {
            FleetUnit::create([
                'catalogue_product_id' => $product->id, 'inventory_no' => 'p494-bag-'.$sort,
                'catalogue_product_variant_id' => $variant->id,
                'current_location_id' => $depot->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
            ]);
        }
    }

    public function test_the_card_asks_the_size_and_the_cart_shows_the_one_that_was_picked(): void
    {
        $this->bag();

        $this->browse(function (Browser $browser) {
            $this->viewport($browser, 1280, 950);
            $browser->visit($this->origin().'/product/p494-bag/')->assertPresent('.calculator__variant select');
            $browser->script(<<<'JS'
                const set = (name, value) => {
                    const el = document.querySelector(`[data-calculator] input[name="${name}"]`);
                    el.value = value;
                    el.dispatchEvent(new Event('input', {bubbles: true}));
                    el.dispatchEvent(new Event('change', {bubbles: true}));
                };
                set('from', '2031-03-04');
                set('to', '2031-03-07');
            JS);
            $browser->pause(700)->screenshot('p494-card-1280');

            // A browser does not send the form while the question is unanswered: the select is `required`
            // with an empty option, so the page stays where it is.
            $browser->clickClearOfTheBar('[data-cart-add] button')->pause(500);
            $this->assertStringContainsString('/product/p494-bag/', $browser->driver->getCurrentURL(), 'without an answer nothing is sent');

            $browser->select('variant', (string) CatalogueProductVariant::query()->where('sort', 1)->value('id'));
            $chosen = trim($browser->text('.calculator__variant select option:checked'));
            $browser->addToTheCart()->visit($this->origin().'/cart/')->assertPresent('.cart__variant');

            $inCart = trim($browser->text('.cart__variant'));
            $browser->screenshot('p494-cart-1280');
            $this->assertSame('Розмір: 175 см, Колір: BIEGE', $chosen, 'the page says it this way');
            $this->assertSame($chosen, $inCart, 'and the cart says it the same way - one assembler (P-40)');

            $browser->visit($this->origin().'/checkout/')
                ->type('#checkout-name', 'Орест Покупець')->type('#checkout-phone', '+38 (050) 123-45-67')
                ->pressClearOfTheBar('button[type=submit]')->waitForLocation('/checkout/delivery/')
                ->radio('method', 'pickup')->pressClearOfTheBar('button[type=submit]')->waitForLocation('/checkout/confirm/')
                ->assertPresent('.checkout__line');
            $inConfirm = trim($browser->text('.checkout__item .cart__variant'));
            $browser->screenshot('p494-confirm-1280');
            $this->assertSame($chosen, $inConfirm, 'and so does the confirmation - all three places, one size');
        });
    }
}
