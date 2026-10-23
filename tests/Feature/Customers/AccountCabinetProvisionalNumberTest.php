<?php

namespace Tests\Feature\Customers;

use App\Modules\Customers\AccountOrders;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-434: the cabinet never prints a provisional number (P-217: "it will change at the cutover, do not promise it to
 * the client"), as the letter (P-376) and the page "done" (P-342) do not. A stable (imported) number is printed as before.
 * The boundary is asked of {@see OrderNumber::isProvisional()}; the cabinet holds no definition of its own.
 */
class AccountCabinetProvisionalNumberTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    /** @return array{0: CustomerAccount, 1: Order, 2: Order} the account, an order with a provisional number, one with a stable number */
    private function world(): array
    {
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => 'buyer@example.com', 'password' => 'correct-horse-9']);
        $account->markEmailAsVerified();
        $client = Client::create(['name' => 'Клієнт', 'phone' => '0501234567', 'phone_key' => '501234567', 'source_site' => 'prokat']);
        $account->clients()->attach($client->id);
        $make = fn (int $number) => Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => 'paid', 'channel' => 'site', 'currency' => 'UAH',
            'total_amount' => '1234.0000', 'discount_amount' => 0, 'shipping_amount' => 0, 'number' => $number,
        ]);

        return [$account, $make(OrderNumber::PROVISIONAL_FROM + 1), $make(2050)];
    }

    public function test_a_provisional_number_is_on_neither_the_list_nor_the_order_page_nor_the_title(): void
    {
        [$account, $provisional] = $this->world();
        $this->actingAs($account, 'customer');

        $list = $this->get($this->at('/account/'))->assertOk()->getContent();
        $page = $this->get($this->at('/account/orders/'.$provisional->id.'/'))->assertOk()->getContent();

        foreach ([$list, $page] as $html) {
            $this->assertStringNotContainsString((string) $provisional->number, $html);
            $this->assertStringContainsString('Замовлення без номера', $html);
        }
        $this->assertMatchesRegularExpression('~<title>[^<]*Замовлення без номера~u', $page, 'the tab title is no promise either');
        // P-434: one phrase, not "Замовлення" with the phrase put into :number.
        $this->assertStringNotContainsString('Замовлення Замовлення без номера', $page);
        $this->assertStringContainsString('<h1>Замовлення без номера</h1>', $page);
    }

    public function test_a_stable_number_is_still_printed(): void
    {
        [$account, , $stable] = $this->world();
        $this->actingAs($account, 'customer');

        $this->assertStringContainsString('#1002050', $this->get($this->at('/account/'))->getContent());
        $this->assertStringContainsString('#1002050', $this->get($this->at('/account/orders/'.$stable->id.'/'))->getContent());
    }

    public function test_the_page_is_given_no_number_for_a_provisional_order(): void
    {
        [$account, $provisional, $stable] = $this->world();

        $this->assertNull(AccountOrders::find($account, $provisional->id)['number']);
        $this->assertSame('#1002050', AccountOrders::find($account, $stable->id)['number']);
    }

    public function test_the_cabinet_holds_no_definition_of_the_boundary_of_its_own(): void
    {
        $files = [base_path('app/Modules/Customers/AccountOrders.php'), ...glob(resource_path('views/sites/prokat/account/*.blade.php'))];
        $code = '';
        foreach ($files as $file) {
            // The docblock may speak of the number; a literal of the boundary may not be in code.
            $code .= preg_replace('~/\*.*?\*/|\{\{--.*?--\}\}~s', '', (string) file_get_contents($file));
        }

        $this->assertStringNotContainsString('100000', str_replace(['100 000'], '', $code));
        $this->assertStringNotContainsString('PROVISIONAL_FROM', $code);
        $this->assertStringContainsString('OrderNumber::isProvisional(', (string) file_get_contents($files[0]), 'it asks the one place that knows');
    }
}
