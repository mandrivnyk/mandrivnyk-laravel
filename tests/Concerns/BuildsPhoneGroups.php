<?php

namespace Tests\Concerns;

use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * P-426: client rows, orders and accounts with INVENTED names, numbers and addresses, for the tests of the claim. One
 * place, so the class fixtures read the same in the service test, the HTTP test and the browser test.
 */
trait BuildsPhoneGroups
{
    private int $legacyOrderId = 5000;

    private function clientRow(string $name, string $key, ?string $email = null, string $source = 'prokat'): Client
    {
        return Client::create([
            'name' => $name, 'phone' => '+38 (0'.substr($key, 0, 2).') '.substr($key, 2), 'phone_key' => $key,
            'email' => $email, 'source_site' => $source,
        ]);
    }

    private function orderOf(Client $client, string $at = '2022-05-01 10:00:00', string $channel = 'site', bool $byStaff = false): Order
    {
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => 'returned', 'channel' => $channel,
            'currency' => 'UAH', 'total_amount' => 1000, 'discount_amount' => 0, 'shipping_amount' => 0,
            'legacy_id' => $this->legacyOrderId++, 'number' => $this->legacyOrderId,
        ]);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => $at]);
        DB::table('order_events')->insert(['order_id' => $order->id, 'type' => 'create', 'occurred_at' => $at, 'legacy_actor_id' => $byStaff ? 1 : null]);

        return $order;
    }

    /** The row of an admin: three orders, all entered by staff, with a link to legacy (the analyzer's staff test). */
    private function staffRow(string $key, ?string $email = null): Client
    {
        $admin = $this->clientRow('Адмінський Рядок', $key, $email);
        ClientLegacyLink::create(['client_id' => $admin->id, 'source' => 'prokat', 'legacy_contact_id' => 1000 + $admin->id]);
        foreach (['2020-01-01', '2021-01-01', '2022-01-01'] as $day) {
            $this->orderOf($admin, "$day 10:00:00", 'site', true);
        }

        return $admin;
    }

    private function accountFor(string $email = 'buyer@example.test', string $name = 'Орест Покупець'): CustomerAccount
    {
        $account = CustomerAccount::create(['name' => $name, 'email' => $email, 'password' => 'correct-horse-9']);
        $account->markEmailAsVerified();

        return $account;
    }

    /** @return list<int> the ids of the orders the account's cabinet lists now */
    private function cabinetOrderIds(CustomerAccount $account): array
    {
        $ids = array_column(\App\Modules\Customers\AccountOrders::listFor($account), 'id');
        sort($ids);

        return $ids;
    }

    /** @param list<\App\Modules\Orders\Models\Order> $orders @return list<int> */
    private function idsOf(array $orders): array
    {
        $ids = array_map(fn (Order $o): int => $o->id, $orders);
        sort($ids);

        return $ids;
    }

    /** What the claim must leave alone: the whole `clients` table and every order's `customer_id`, as numbers. */
    private function untouchedNumbers(): array
    {
        return [
            'clients' => DB::table('clients')->count(),
            'clients_hash' => md5(json_encode(DB::table('clients')->orderBy('id')->get()->all())),
            'orders' => DB::table('orders')->count(),
            'customer_ids' => md5(json_encode(DB::table('orders')->orderBy('id')->pluck('customer_id', 'id')->all())),
        ];
    }
}
