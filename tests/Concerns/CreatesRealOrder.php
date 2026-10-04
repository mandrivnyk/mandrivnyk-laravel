<?php

namespace Tests\Concerns;

use App\Modules\Orders\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * P-62: `orders.customer_id`, `rental_bookings.order_id` and `deposits.order_id`
 * are real foreign keys, so a test that needs "an order" must have one, and
 * the order needs a client. Before P-62 tests wrote `order_id => 1` into thin
 * air; that no longer inserts.
 *
 * `deleteFixtureOrders()` is for tests without RefreshDatabase: deleting the
 * order cascades to its bookings and deposits, then the client goes.
 */
trait CreatesRealOrder
{
    protected const FIXTURE_CLIENT = 'p62-fixture';

    protected function realClientId(): int
    {
        return DB::table('clients')->insertGetId([
            'name' => self::FIXTURE_CLIENT, 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function realOrderId(): int
    {
        $clientId = $this->realClientId();

        return DB::table('orders')->insertGetId([
            'site' => 'prokat', 'number' => Order::nextNumber(), 'customer_id' => $clientId, 'status' => 'request', 'channel' => 'site',
            'currency' => 'UAH', 'total_amount' => 1, 'discount_amount' => 0, 'shipping_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function deleteFixtureOrders(): void
    {
        $clients = DB::table('clients')->where('name', self::FIXTURE_CLIENT)->pluck('id');
        DB::table('orders')->whereIn('customer_id', $clients)->delete();
        DB::table('clients')->whereIn('id', $clients)->delete();
    }
}
