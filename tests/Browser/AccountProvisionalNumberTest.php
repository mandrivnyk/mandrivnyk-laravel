<?php

namespace Tests\Browser;

use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * P-434 in a real Chrome, after a real sign-in (the session is part of the path): the list and the page of an order with a
 * provisional number show no number, only "order without a number"; an order with a stable number shows it.
 * Screenshots: cabinet-provisional-list, cabinet-provisional-order.
 */
class AccountProvisionalNumberTest extends DuskTestCase
{
    private const ORIGIN = 'http://prokat.mandrivnyk.test:8000';

    public function test_the_cabinet_promises_no_provisional_number(): void
    {
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => 'prov@example.com', 'password' => 'long-enough-1']);
        $account->markEmailAsVerified();
        $client = Client::create(['name' => 'Клієнт', 'phone' => '0501234567', 'phone_key' => '501234567', 'source_site' => 'prokat']);
        $account->clients()->attach($client->id);
        $make = fn (int $n) => Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => 'paid', 'channel' => 'site', 'currency' => 'UAH',
            'total_amount' => '1234.0000', 'discount_amount' => 0, 'shipping_amount' => 0, 'number' => $n,
        ]);
        $provisional = $make(OrderNumber::PROVISIONAL_FROM + 1);
        $make(2050);

        $this->browse(function (Browser $browser) use ($provisional) {
            $this->viewport($browser, 1280, 900);
            $browser->visit(self::ORIGIN.'/')->driver->manage()->deleteAllCookies();
            $browser->visit(self::ORIGIN.'/account/login/')
                ->type('#account-email', 'prov@example.com')->type('#account-password', 'long-enough-1')
                ->press('Увійти')->waitForText('Вітаємо, Орест!');
            $browser->assertSee('Замовлення без номера')->assertSee('#1002050')
                ->assertDontSee('100001')->screenshot('cabinet-provisional-list');

            $browser->visit(self::ORIGIN.'/account/orders/'.$provisional->id.'/')->assertSee('Замовлення без номера')->assertDontSee('Замовлення Замовлення')
                ->assertDontSee('100001')->screenshot('cabinet-provisional-order');
            $this->assertStringNotContainsString('100001', $browser->driver->getTitle());
        });
    }
}
