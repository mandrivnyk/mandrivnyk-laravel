<?php

namespace Tests\Feature\Sites;

use App\Modules\Customers\AccountClients;
use App\Modules\Customers\AccountOrders;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-425, as P-429 left it: an order placed signed in lands on a client row one of ITS OWN earlier orders stands on
 * instead of making a fresh row, and the contacts step starts from the account. The rule (written in
 * {@see AccountClients}): same number as a row of the account's own orders -> that row;
 * otherwise a new FREE row, nothing is ever linked (`customer_account_client` is the claim's alone, P-426);
 * a row not made by the account's own order is never taken, whatever its number. A guest is unchanged (CheckoutTest).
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

    /** Client rows the account's own orders stand on (P-429: the only thing that makes a row "its own"). */
    private function placedOn(CustomerAccount $account): array
    {
        return Order::query()->where('placed_by_account_id', $account->id)->orderBy('id')->pluck('customer_id')->map(fn ($i) => (int) $i)->unique()->values()->all();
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
        $owned = collect($this->placedOn($account));
        $this->assertCount(1, $owned);
        $this->assertSame(0, DB::table('customer_account_client')->count(), 'checkout links nothing (P-429)');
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
        $this->assertCount(1, $this->placedOn($account));

        $this->order($this->typed('+38 (067) 765-43-21', 'Для друга'));
        $this->order($this->typed('067 765 43 21', 'Для друга'));

        $this->assertSame(0, DB::table('customer_account_client')->count(), 'no row is linked, the own one included');
        $friendRows = Client::query()->where('phone_key', '677654321')->get();
        // P-429: the first friend order made the row, so the second one stands on the SAME row (an own order is on it)
        $this->assertCount(1, $friendRows, 'the second order of the same number sits on the row the first one made');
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

        $this->assertSame(2, Order::query()->whereIn('customer_id', $this->placedOn($account))->where('placed_by_account_id', $account->id)->count(), 'both orders stand on the row of the account\'s own orders');
        $this->assertSame(0, $account->clients()->count(), 'and the claim\'s source is empty: the cabinet\'s first way finds nothing');
        $this->assertCount(2, AccountOrders::listFor($account));
    }

    /** P-429 (replaces P-428's test that the first order LINKS its row: that link is cancelled). */
    public function test_no_order_links_anything_and_a_guest_order_has_no_placer(): void
    {
        $account = $this->account();
        $this->actingAs($account, 'customer');
        $this->order($this->typed());
        $first = Order::query()->where('channel', 'site')->firstOrFail();
        $this->assertSame(0, DB::table('customer_account_client')->count(), 'even the first order links nothing');
        $this->assertSame(0, $account->clients()->count());
        $this->assertSame($account->id, (int) $first->placed_by_account_id);

        $this->order($this->typed('067 765 43 21', 'Для друга'));
        $this->order($this->typed());
        $this->assertSame(0, DB::table('customer_account_client')->count(), 'after any number of orders');

        auth('customer')->logout();
        $this->order($this->typed('+38 (063) 111-22-33', 'Гість'));
        $guest = Order::query()->where('channel', 'site')->orderByDesc('id')->firstOrFail();
        $this->assertNull($guest->placed_by_account_id);
        $this->assertSame(0, DB::table('customer_account_client')->count());
    }

    /** P-429: the FIRST order on a number that is not the buyer's leaves that row free, so its holder can still claim it. */
    public function test_the_first_order_on_someone_elses_number_leaves_the_row_free(): void
    {
        $account = $this->account();
        $this->actingAs($account, 'customer');
        $this->order($this->typed('+38 (067) 765-43-21', 'Для друга'));

        $row = Client::query()->where('phone_key', '677654321')->firstOrFail();
        $this->assertSame(0, DB::table('customer_account_client')->where('client_id', $row->id)->count());
        $this->assertSame((int) $row->id, (int) Order::query()->where('channel', 'site')->firstOrFail()->customer_id);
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
        $this->assertSame([(int) $order->customer_id], $this->placedOn($account), 'its own order made a new row; the stranger\'s stays untouched');
        $this->assertSame(0, DB::table('customer_account_client')->count());
    }

    /** P-429: a row another ACCOUNT's order stands on is not this account's own either, even on the same number. */
    public function test_a_row_another_accounts_order_stands_on_is_not_taken(): void
    {
        $other = $this->account('other@example.com');
        $this->actingAs($other, 'customer');
        $this->order($this->typed());
        $theirs = (int) Order::query()->where('channel', 'site')->firstOrFail()->customer_id;
        auth('customer')->logout();

        $account = $this->account();
        $this->actingAs($account, 'customer');
        $this->order($this->typed());

        $mine = $this->placedOn($account);
        $this->assertCount(1, $mine);
        $this->assertNotSame($theirs, $mine[0]);
        $this->assertSame(1, Order::query()->where('customer_id', $theirs)->count());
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
