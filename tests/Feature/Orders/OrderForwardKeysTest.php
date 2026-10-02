<?php

namespace Tests\Feature\Orders;

use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * P-62: behaviour of the three keys that used to be bare columns.
 * orders.customer_id RESTRICTs; rental_bookings.order_id and deposits.order_id CASCADE.
 */
class OrderForwardKeysTest extends TestCase
{
    use RefreshDatabase;

    private function order(): Order
    {
        $client = Client::create(['name' => 'FK Client', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function bookingFor(int $orderId): int
    {
        $locationId = DB::table('locations')->insertGetId([
            'code' => 'fk-'.$orderId, 'name' => 'FK', 'role' => 'customer', 'address' => 'FK', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('rental_bookings')->insertGetId([
            'order_id' => $orderId, 'catalogue_product_id' => null, 'quantity' => 1,
            'date_from' => '2026-10-10', 'date_to' => '2026-10-11', 'billed_days' => 1, 'is_weekend' => false,
            'unit_price' => 1, 'total_price' => 1, 'deposit_amount' => null,
            'status' => 'request', 'channel' => 'site',
            'pickup_location_id' => $locationId, 'return_location_id' => $locationId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function depositFor(int $orderId): int
    {
        return DB::table('deposits')->insertGetId([
            'order_id' => $orderId, 'kind' => 'cash', 'status' => 'expected',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_deleting_a_client_who_has_orders_is_refused(): void
    {
        $order = $this->order();

        try {
            Client::whereKey($order->customer_id)->delete();
            $this->fail('the client with an order was deleted');
        } catch (QueryException $e) {
            $this->assertStringContainsString('foreign key constraint', strtolower($e->getMessage()));
        }

        $this->assertSame(1, Client::whereKey($order->customer_id)->count());
        $this->assertSame(1, Order::whereKey($order->id)->count());
    }

    public function test_a_client_without_orders_is_still_deletable(): void
    {
        $client = Client::create(['name' => 'Lonely', 'source_site' => 'prokat']);

        $this->assertSame(1, Client::whereKey($client->id)->delete());
    }

    public function test_an_order_cannot_point_to_a_missing_client(): void
    {
        $this->expectException(QueryException::class);
        Order::create([
            'site' => 'prokat', 'customer_id' => 999999, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '1', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    public function test_a_booking_and_a_deposit_cannot_point_to_a_missing_order(): void
    {
        try {
            $this->bookingFor(999999);
            $this->fail('booking accepted a missing order');
        } catch (QueryException) {
            $this->assertSame(0, DB::table('rental_bookings')->count());
        }

        $this->expectException(QueryException::class);
        $this->depositFor(999999);
    }

    public function test_deleting_an_order_takes_its_bookings_and_deposits_with_it(): void
    {
        $order = $this->order();
        $other = $this->order();
        $this->bookingFor($order->id);
        $this->bookingFor($order->id);
        $this->depositFor($order->id);
        $keptBooking = $this->bookingFor($other->id);
        $keptDeposit = $this->depositFor($other->id);

        $order->delete();

        $this->assertSame(0, DB::table('rental_bookings')->where('order_id', $order->id)->count());
        $this->assertSame(0, DB::table('deposits')->where('order_id', $order->id)->count());
        $this->assertSame([$keptBooking], DB::table('rental_bookings')->pluck('id')->all());
        $this->assertSame([$keptDeposit], DB::table('deposits')->pluck('id')->all());
        $this->assertSame(1, $this->orderCount($other->id));
    }

    private function orderCount(int $id): int
    {
        return Order::whereKey($id)->count();
    }
}
