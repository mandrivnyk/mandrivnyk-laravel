<?php

namespace Tests\Feature\Customers;

use App\Modules\Customers\AccountOrders;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesStorefrontRecords;
use Tests\TestCase;

/**
 * P-424: the buyer's cabinet. Every request is a real HTTP request through the router and the middleware.
 * Held here: the buyer sees their own orders newest first with dates, state captions, stored sums and deposit
 * terms; another client's order is a 404 by direct address; nothing internal is printed; the pages only read.
 */
class AccountCabinetTest extends TestCase
{
    use CreatesStorefrontRecords;
    use RefreshDatabase;

    private function account(string $email = 'buyer@example.com'): CustomerAccount
    {
        $account = CustomerAccount::create(['name' => 'Орест', 'email' => $email, 'password' => 'correct-horse-9']);
        $account->markEmailAsVerified();

        return $account;
    }

    private function client(?CustomerAccount $owner = null, string $phone = '0501234567'): Client
    {
        $client = Client::create(['name' => 'Клієнт', 'phone' => $phone, 'phone_key' => substr($phone, -9), 'source_site' => 'prokat']);
        $owner?->clients()->attach($client->id);

        return $client;
    }

    /** @param array<string, mixed> $attributes */
    private function order(Client $client, int $number, string $status = 'paid', array $attributes = []): Order
    {
        $order = Order::create($attributes + [
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => $status, 'channel' => 'site', 'currency' => 'UAH',
            'total_amount' => '1234.5600', 'discount_amount' => 0, 'shipping_amount' => 0, 'number' => $number,
        ]);

        return $order;
    }

    private function rent(Order $order, string $slug, string $from, string $to, ?string $deposit = '3000.00', string $name = 'Намет Тест', string $sum = '900.0000'): RentalBooking
    {
        $product = $this->product($slug);
        $place = Location::query()->first() ?? Location::create(['code' => 'cab', 'name' => 'Cab', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $booking = RentalBooking::create([
            'order_id' => $order->id, 'catalogue_product_id' => $product->id, 'quantity' => 1, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 3, 'is_weekend' => false, 'unit_price' => 300, 'total_price' => $sum, 'deposit_amount' => $deposit,
            'status' => 'paid', 'channel' => 'site', 'pickup_location_id' => $place->id, 'return_location_id' => $place->id,
        ]);
        $order->items()->create([
            'catalogue_product_id' => $product->id, 'rental_booking_id' => $booking->id, 'kind' => OrderItemKind::Rental,
            'name_snapshot' => $name, 'unit_price' => 300, 'quantity' => 1, 'total_price' => $sum,
        ]);

        return $booking;
    }

    private function signedIn(CustomerAccount $account): static
    {
        return $this->actingAs($account, 'customer');
    }

    public function test_the_list_shows_the_buyers_orders_newest_first_with_dates_caption_and_the_stored_total(): void
    {
        $account = $this->account();
        $client = $this->client($account);
        $old = $this->order($client, 1001, 'returned');
        $this->rent($old, 'old-tent', '2031-05-01', '2031-05-04');
        $old->forceFill(['created_at' => '2031-01-01 10:00:00'])->saveQuietly();
        $new = $this->order($client, 1002, 'paid', ['total_amount' => '12345.4900']);
        $this->rent($new, 'new-tent', '2031-08-12', '2031-08-14');
        $new->forceFill(['created_at' => '2031-06-01 10:00:00'])->saveQuietly();

        $html = $this->signedIn($account)->get($this->at('/account/'))->assertOk()->getContent();

        $this->assertLessThan(strpos($html, '#1001001'), strpos($html, '#1001002'), 'newest first');
        $this->assertStringContainsString('з 12.08.2031 до 14.08.2031', $html);
        $this->assertStringContainsString('Оплачена бронь', $html);
        $this->assertStringNotContainsString('>paid<', $html, 'a caption, not the internal code');
        $this->assertStringContainsString('12 345 грн', $html);
        $this->assertStringNotContainsString('днів', $html, 'a date, not "in N days"');
    }

    public function test_the_caption_follows_the_language_and_the_saved_caption(): void
    {
        $account = $this->account();
        $client = $this->client($account);
        $this->order($client, 1001, 'issued');
        DB::table('order_status_labels')->where('code', 'issued')->update(['name_uk' => 'У вас на руках', 'name_ru' => 'У вас на руках (ru)']);

        $this->signedIn($account);
        $this->assertStringContainsString('У вас на руках<', $this->get($this->at('/account/'))->getContent());
        $this->assertStringContainsString('У вас на руках (ru)<', $this->get($this->at('/ru/account/'))->getContent());
    }

    public function test_an_account_without_orders_says_why_and_what_to_do(): void
    {
        $account = $this->account();
        $this->order($this->client(), 1001); // somebody else's, not owned by the account

        $html = $this->signedIn($account)->get($this->at('/account/'))->assertOk()->getContent();

        $this->assertStringContainsString('Замовлень поки немає', $html);
        $this->assertStringContainsString('До каталогу', $html);
        $this->assertStringNotContainsString('#1001001', $html);
        $this->assertStringNotContainsString('cabinet__orders', $html);
    }

    public function test_the_order_page_shows_what_was_taken_when_to_return_and_the_recorded_deposit_terms(): void
    {
        $account = $this->account();
        $client = $this->client($account);
        $order = $this->order($client, 1002, 'verbal', [
            'deposit_document_percent' => 50, 'deposit_documents' => ['Водійські права', 'Закордонний паспорт'], 'deposit_forms' => ['Готівка'],
        ]);
        $this->rent($order, 'tent-a', '2031-08-12', '2031-08-14', '3000.00', 'Намет А', '900.0000');
        $this->rent($order, 'tent-b', '2031-08-12', '2031-08-16', '1500.00', 'Намет Б', '500.0000');

        $html = $this->signedIn($account)->get($this->at('/account/orders/'.$order->id.'/'))->assertOk()->getContent();

        foreach (['#1001002', 'Підтверджено по телефону', 'Намет А × 1', 'Намет Б × 1', 'з 12.08.2031 до 14.08.2031', 'з 12.08.2031 до 16.08.2031',
            'Повернути до', '16.08.2031', '900 грн', '500 грн', '1 235 грн', '3 000 грн', '1 500 грн', '4 500 грн',
            'грошима вносите 50% суми застави', 'Водійські права, Закордонний паспорт', 'Готівка'] as $expected) {
            $this->assertStringContainsString($expected, $html, $expected);
        }
        $this->assertStringNotContainsString('verbal', $html);
    }

    public function test_an_individual_deposit_shows_its_sum_and_note_and_an_unrecorded_one_says_it_is_not_known(): void
    {
        $account = $this->account();
        $client = $this->client($account);
        $custom = $this->order($client, 1002, 'paid', ['deposit_custom_amount' => '2500.00', 'deposit_custom_note' => 'Постійний клієнт']);
        $this->rent($custom, 'tent-c', '2031-08-12', '2031-08-14');
        $legacy = $this->order($client, 1003, 'paid');
        $this->rent($legacy, 'tent-d', '2031-09-12', '2031-09-14', null);

        $this->signedIn($account);
        $html = $this->get($this->at('/account/orders/'.$custom->id.'/'))->assertOk()->getContent();
        $this->assertStringContainsString('Індивідуальна застава', $html);
        $this->assertStringContainsString('2 500 грн', $html);
        $this->assertStringContainsString('Постійний клієнт', $html);

        $html = $this->get($this->at('/account/orders/'.$legacy->id.'/'))->assertOk()->getContent();
        $this->assertStringContainsString('Умови застави в цьому замовленні не записані', $html);
        $this->assertStringNotContainsString('грошима вносите', $html, 'no percent is invented for an order that has none recorded');
    }

    public function test_the_order_reads_its_own_recorded_terms_not_todays_settings(): void
    {
        $account = $this->account();
        $order = $this->order($this->client($account), 1002, 'paid', ['deposit_document_percent' => 40, 'deposit_documents' => ['Паспорт'], 'deposit_forms' => ['Готівка']]);
        $this->rent($order, 'tent-e', '2031-08-12', '2031-08-14');
        RentalShopSetting::fetch()->update(['deposit_document_percent' => 70, 'deposit_documents' => ['Інше'], 'deposit_forms' => ['Картка']]);

        $html = $this->signedIn($account)->get($this->at('/account/orders/'.$order->id.'/'))->assertOk()->getContent();

        $this->assertStringContainsString('вносите 40% суми', $html);
        $this->assertStringContainsString('Паспорт', $html);
        $this->assertStringNotContainsString('70%', $html);
        $this->assertStringNotContainsString('Картка', $html);
    }

    public function test_the_shown_sums_are_the_stored_ones_and_nothing_is_recalculated(): void
    {
        $account = $this->account();
        // A total that no arithmetic over the lines and the discount would give: it must be shown as stored.
        $order = $this->order($this->client($account), 1002, 'paid', ['total_amount' => '777.0000', 'discount_amount' => '50.0000', 'shipping_amount' => '99.0000']);
        $this->rent($order, 'tent-f', '2031-08-12', '2031-08-14', '3000.00', 'Намет Ф', '900.0000');

        $html = $this->signedIn($account)->get($this->at('/account/orders/'.$order->id.'/'))->assertOk()->getContent();

        $this->assertStringContainsString('777 грн', $html);
        $this->assertStringContainsString('900 грн', $html);
        $this->assertStringNotContainsString('50 грн', $html);
        $this->assertStringNotContainsString('99 грн', $html);
    }

    public function test_another_clients_order_is_not_opened_by_its_address(): void
    {
        $mine = $this->account();
        $this->client($mine);
        $theirs = $this->account('other@example.com');
        $foreign = $this->order($this->client($theirs, '0679876543'), 1999);
        $this->rent($foreign, 'tent-g', '2031-08-12', '2031-08-14', '3000.00', 'Чужий намет');
        $unowned = $this->order($this->client(null, '0931111111'), 2000);

        $this->signedIn($mine);
        foreach ([$foreign->id, $unowned->id, 999999] as $id) {
            $response = $this->get($this->at('/account/orders/'.$id.'/'));
            $response->assertNotFound();
            $this->assertStringNotContainsString('Чужий намет', $response->getContent());
            $this->assertStringNotContainsString('1999', $response->getContent());
        }
        $this->assertSame($this->get($this->at('/account/orders/'.$foreign->id.'/'))->getStatusCode(), $this->get($this->at('/account/orders/999999/'))->getStatusCode(), 'foreign and missing answer alike');
    }

    public function test_a_guest_and_an_unconfirmed_account_are_sent_to_sign_in(): void
    {
        $order = $this->order($this->client($this->account()), 1002);
        $order2 = $this->order($this->client(null, '0937777777'), 1003);

        $this->get($this->at('/account/orders/'.$order->id.'/'))->assertRedirect($this->at('/account/login/'));

        $unconfirmed = CustomerAccount::create(['name' => 'Х', 'email' => 'unc@example.com', 'password' => 'correct-horse-9']);
        $unconfirmed->clients()->attach($order2->customer_id);
        $this->actingAs($unconfirmed, 'customer')->get($this->at('/account/orders/'.$order2->id.'/'))->assertRedirect($this->at('/account/login/'));
    }

    public function test_the_pages_print_nothing_internal(): void
    {
        $account = $this->account();
        $order = $this->order($this->client($account), 1002, 'paid', [
            'comment' => 'ВНУТРІШНЯ-ПРИМІТКА-МЕНЕДЖЕРА', 'discount_amount' => '123.0000', 'discount_reason' => 'regular',
            'delivery_address' => 'ВУЛИЦЯ-ДОСТАВКИ', 'locale' => 'uk',
        ]);
        $this->rent($order, 'tent-h', '2031-08-12', '2031-08-14');
        OrderEvent::create(['order_id' => $order->id, 'type' => 'comment', 'occurred_at' => now(), 'note' => 'ПОДІЯ-ЖУРНАЛУ']);

        $this->signedIn($account);
        foreach (['/account/', '/account/orders/'.$order->id.'/'] as $path) {
            $html = $this->get($this->at($path))->assertOk()->getContent();
            foreach (['ВНУТРІШНЯ-ПРИМІТКА-МЕНЕДЖЕРА', 'ПОДІЯ-ЖУРНАЛУ', 'ВУЛИЦЯ-ДОСТАВКИ', 'regular', '123 грн', 'legacy', 'event'] as $internal) {
                $this->assertStringNotContainsString($internal, $html, "{$path} prints {$internal}");
            }
        }

        $row = AccountOrders::find($account, $order->id);
        $this->assertSame(['id', 'number', 'status', 'from', 'to', 'total', 'lines', 'deposit'], array_keys($row), 'the whole of what the order page is given');
        $this->assertSame(['name', 'quantity', 'sum', 'rental', 'cancelled', 'from', 'to', 'deposit'], array_keys($row['lines'][0]));
    }

    public function test_the_cabinet_only_reads(): void
    {
        $account = $this->account();
        $order = $this->order($this->client($account), 1002, 'paid', ['deposit_document_percent' => 50, 'deposit_documents' => ['Паспорт'], 'deposit_forms' => ['Готівка']]);
        $this->rent($order, 'tent-i', '2031-08-12', '2031-08-14');
        $before = [Order::count(), RentalBooking::count(), $order->fresh()->updated_at->toISOString(), OrderEvent::count()];

        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|drop|create|truncate)\b/i', $q->sql) === 1) {
                $writes[] = $q->sql;
            }
        });
        $this->signedIn($account);
        $this->get($this->at('/account/'))->assertOk();
        $this->get($this->at('/account/orders/'.$order->id.'/'))->assertOk();
        $this->get($this->at('/account/orders/999999/'))->assertNotFound();

        // The session store may write its own row; the cabinet's data may not be touched at all.
        $this->assertSame([], array_values(array_filter($writes, fn (string $sql): bool => ! str_contains($sql, 'sessions'))), 'a page of the cabinet wrote');
        $this->assertSame($before, [Order::count(), RentalBooking::count(), $order->fresh()->updated_at->toISOString(), OrderEvent::count()]);
    }

    public function test_no_route_of_the_cabinet_is_anything_but_get(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            if (str_contains($route->uri(), 'account/orders')) {
                $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
            }
        }
        $this->assertTrue(collect(app('router')->getRoutes())->contains(fn ($r) => str_contains($r->uri(), 'account/orders')), 'the route exists');
    }
}
