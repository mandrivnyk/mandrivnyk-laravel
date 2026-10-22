<?php

namespace Tests\Browser;

use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Laravel\Dusk\Browser;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\DuskTestCase;

/**
 * P-425 in a real Chrome: a buyer signs in through the form, makes two orders by the pages, and both stand on ONE
 * client row; the second contacts step opens with the name and number typed the first time.
 *
 * What this does NOT show: the cabinet's list of orders. That page is P-424 and does not exist yet; the only page
 * behind the sign-in today is `/account/`, which is opened at the end to show the buyer is still in. That both orders
 * are the account's is read from the data (the rows), not from a page.
 */
class CheckoutAccountClientTest extends DuskTestCase
{
    use CreatesStorefrontRecords;

    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    private function placeOne(Browser $browser): void
    {
        $browser->visit(self::ORIGIN.'/product/ac-tent/')->waitFor('[data-cart-add] button');
        $browser->script("document.querySelector('[data-calculator] [name=from]').value = '2031-07-12'; document.querySelector('[data-calculator] [name=to]').value = '2031-07-15';");
        $browser->click('[data-cart-add] button')->waitForLocation('/cart/')->visit(self::ORIGIN.'/checkout/');
    }

    private function finish(Browser $browser): void
    {
        $browser->press('button[type=submit]')->waitForLocation('/checkout/delivery/')
            ->radio('method', 'pickup')->press('button[type=submit]')->waitForLocation('/checkout/confirm/')
            ->press('button[type=submit]')->waitForLocation('/checkout/success/');
    }

    public function test_two_orders_of_one_signed_in_buyer_share_one_client_and_the_form_remembers_them(): void
    {
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $product = $this->product('ac-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 3]);
        foreach ([1, 2, 3] as $day) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => 'orest@example.com', 'password' => 'long-enough-1']);
        $account->markEmailAsVerified();
        $clientsBefore = Client::count();

        $this->browse(function (Browser $browser) use ($account, $clientsBefore) {
            $this->viewport($browser, 1280, 900);
            $browser->visit(self::ORIGIN.'/account/login/')
                ->type('#account-email', 'orest@example.com')->type('#account-password', 'long-enough-1')
                ->press('Увійти')->waitForText('Вітаємо, Орест!');

            // first order: nothing typed before, so the form starts from the account's name and e-mail
            $this->placeOne($browser);
            $this->assertSame('Орест', $browser->value('#checkout-name'));
            $this->assertSame('orest@example.com', $browser->value('#checkout-email'));
            $browser->screenshot('checkout-account-first-order');
            $browser->type('#checkout-name', 'Орест Покупець')->type('#checkout-phone', '+38 (050) 123-45-67');
            $this->finish($browser);

            // second order: the form opens with what was typed the first time
            $this->placeOne($browser);
            $this->assertSame('Орест Покупець', $browser->value('#checkout-name'));
            $this->assertSame('+38 (050) 123-45-67', $browser->value('#checkout-phone'));
            $browser->screenshot('checkout-account-second-order');
            $this->finish($browser);

            $browser->visit(self::ORIGIN.'/account/')->assertSee('Вітаємо, Орест!');

            $this->assertSame($clientsBefore + 1, Client::count(), 'two orders, one new client row');
            $owned = $account->clients()->pluck('clients.id');
            $this->assertCount(1, $owned);
            $this->assertSame([$owned[0], $owned[0]], Order::query()->where('channel', 'site')->orderBy('id')->pluck('customer_id')->all());
        });
    }
}
