<?php

namespace Tests\Feature\Sites;

use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Modules\Customers\AccountOrders;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-425: an order placed signed in lands on a client row the account OWNS instead of making a fresh row, and the
 * contacts step starts from the account. The rule (written in {@see \App\Modules\Customers\AccountClients}):
 * same number as an owned row -> that row; no owned row or ANOTHER number -> a new row linked to the account;
 * a row the account does not own is never taken, whatever its number. A guest is unchanged (CheckoutTest).
 * Every request is a real HTTP request through the router.
 */
class CheckoutAccountClientTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Location::create(['code' => 'ac', 'name' => 'Ac', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $product = $this->product('ac-tent');
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 90, 'tier_count' => 14]);
        for ($day = 1; $day <= 14; $day++) {
            $tariff->tiers()->create(['day' => $day, 'price' => 100 * $day]);
        }
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'price' => 3000, 'is_available' => true, 'sort' => 0]);
    }

    private function account(string $email = 'buyer@example.com'): CustomerAccount
    {
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => $email, 'password' => 'correct-horse-9']);
        $account->markEmailAsVerified();

        return $account;
    }

    /** The whole way through as the browser goes it, with the contacts as typed. */
    private function order(array $contact): void
    {
        $this->post($this->at('/cart/add/'), ['product' => 'ac-tent', 'from' => '2031-08-12', 'to' => '2031-08-14', 'quantity' => 1])->assertRedirect();
        $this->post($this->at('/checkout/'), $contact)->assertStatus(303);
        $this->post($this->at('/checkout/delivery/'), ['method' => 'pickup'])->assertStatus(303);
        $this->post($this->at('/checkout/confirm/'), ['comment' => ''])->assertRedirect($this->at('/checkout/success/'));
    }

    private function typed(string $phone = '+38 (050) 123-45-67', string $name = 'Орест Покупець'): array
    {
        return ['name' => $name, 'phone' => $phone, 'email' => 'buyer@example.com'];
    }

    public function test_two_orders_of_one_account_stand_on_the_same_single_client_row(): void
    {
        $account = $this->account();
        $before = Client::count();

        $this->actingAs($account, 'customer');
        $this->order($this->typed());
        $this->order($this->typed('050 123 45 67'));

        $this->assertSame($before + 1, Client::count(), 'one row for both orders, not one per order');
        $owned = $account->clients()->pluck('clients.id');
        $this->assertCount(1, $owned);
        $orders = Order::query()->where('channel', 'site')->get();
        $this->assertCount(2, $orders);
        $this->assertSame([$owned[0], $owned[0]], $orders->pluck('customer_id')->all());
    }

    /**
     * P-428 (replaces P-425's test of the same place, which held the OLD rule: two rows for the account).
     * A number typed for someone else leaves a FREE row; the account keeps one row; the orders are still its own
     * through `placed_by_account_id`, and the list of the cabinet holds each exactly once.
     */
    public function test_another_number_leaves_a_free_row_and_the_order_stays_the_placers_through_the_order_itself(): void
    {
        $account = $this->account();
        $this->actingAs($account, 'customer');
        $this->order($this->typed());
        $ownRows = $account->clients()->count();
        $this->assertSame(1, $ownRows);

        $this->order($this->typed('+38 (067) 765-43-21', 'Для друга'));
        $this->order($this->typed('067 765 43 21', 'Для друга'));

        $this->assertSame($ownRows, $account->clients()->count(), 'the account has as many rows as before the friend orders');
        $friendRows = Client::query()->where('phone_key', '677654321')->get();
        $this->assertCount(2, $friendRows, 'two orders, two rows, as for a guest');
        foreach ($friendRows as $row) {
            $this->assertSame(0, DB::table('customer_account_client')->where('client_id', $row->id)->count(), 'the row is free');
        }
        $this->assertSame(3, Order::query()->where('placed_by_account_id', $account->id)->count());
        $this->assertCount(3, AccountOrders::listFor($account), 'all three in the cabinet, the own one once although two ways fit it');
    }

    public function test_an_order_that_fits_both_ways_is_one_row_of_the_list(): void
    {
        $account = $this->account();
        $this->actingAs($account, 'customer');
        $this->order($this->typed());
        $this->order($this->typed());

        $this->assertSame(2, Order::query()->whereIn('customer_id', $account->clients()->select('clients.id'))->where('placed_by_account_id', $account->id)->count(), 'both ways fit');
        $this->assertCount(2, AccountOrders::listFor($account));
    }

    public function test_the_first_order_links_its_own_row_and_a_guest_order_has_no_placer(): void
    {
        $account = $this->account();
        $this->actingAs($account, 'customer');
        $this->order($this->typed());
        $first = Order::query()->where('channel', 'site')->firstOrFail();
        $this->assertSame([(int) $first->customer_id], $account->clients()->pluck('clients.id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame($account->id, (int) $first->placed_by_account_id);

        auth('customer')->logout();
        $this->order($this->typed('+38 (063) 111-22-33', 'Гість'));
        $guest = Order::query()->where('channel', 'site')->orderByDesc('id')->firstOrFail();
        $this->assertNull($guest->placed_by_account_id);
        $this->assertSame(1, $account->clients()->count());
    }

    public function test_a_row_the_account_does_not_own_is_never_taken_even_on_the_same_number(): void
    {
        $stranger = Client::create(['name' => 'Хтось', 'phone' => '0501234567', 'phone_key' => '501234567', 'source_site' => 'prokat']);
        $account = $this->account();
        $this->actingAs($account, 'customer');
        $this->order($this->typed());

        $order = Order::query()->where('channel', 'site')->firstOrFail();
        $this->assertNotSame($stranger->id, (int) $order->customer_id);
        $this->assertSame(0, Order::query()->where('customer_id', $stranger->id)->count());
        $this->assertSame([(int) $order->customer_id], $account->clients()->pluck('clients.id')->map(fn ($i) => (int) $i)->all());
        $this->assertFalse($stranger->fresh()->is($account->clients()->first()));
    }

    public function test_the_contacts_step_starts_from_the_account(): void
    {
        $account = $this->account();
        $this->actingAs($account, 'customer');
        $this->post($this->at('/cart/add/'), ['product' => 'ac-tent', 'from' => '2031-08-12', 'to' => '2031-08-14', 'quantity' => 1]);

        // no order yet: the account's name and e-mail, an empty number
        $html = $this->get($this->at('/checkout/'))->assertOk()->getContent();
        $this->assertStringContainsString('value="Орест"', $html);
        $this->assertStringContainsString('value="buyer@example.com"', $html);

        // after an order: the name and number as typed that time
        $this->order($this->typed());
        $this->post($this->at('/cart/add/'), ['product' => 'ac-tent', 'from' => '2031-08-12', 'to' => '2031-08-14', 'quantity' => 1]);
        $html = $this->get($this->at('/checkout/'))->assertOk()->getContent();
        $this->assertStringContainsString('value="Орест Покупець"', $html);
        $this->assertStringContainsString('value="+38 (050) 123-45-67"', $html);
    }

    public function test_a_guest_still_gets_an_empty_form_and_a_row_per_order(): void
    {
        $this->post($this->at('/cart/add/'), ['product' => 'ac-tent', 'from' => '2031-08-12', 'to' => '2031-08-14', 'quantity' => 1]);
        $this->assertStringContainsString('name="name" value=""', $this->get($this->at('/checkout/'))->getContent());
        $this->order($this->typed());
        $this->order($this->typed());

        $this->assertSame(2, Client::count());
        $this->assertSame(0, \DB::table('customer_account_client')->count());
    }
}
