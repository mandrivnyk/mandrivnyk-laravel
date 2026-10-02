<?php

namespace Tests\Feature\Orders;

use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * Owner's decision of 2026-10-02 (blocker of P-59): the catalogue keys of an
 * order position are nullable, `name_snapshot` stays the mandatory trace.
 */
class OrderCatalogueKeysNullableTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private function column(string $table, string $name): array
    {
        return collect(Schema::getColumns($table))->firstWhere('name', $name);
    }

    private function order(): Order
    {
        return Order::create([
            'site' => 'prokat', 'customer_id' => $this->realClientId(), 'status' => OrderStatus::Request, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function itemAttributes(Order $order, array $override = []): array
    {
        return $override + [
            'order_id' => $order->id, 'catalogue_product_id' => null, 'catalogue_product_variant_id' => null,
            'kind' => OrderItemKind::Sale, 'name_snapshot' => 'Tent Gone 2',
            'unit_price' => '100', 'quantity' => '1', 'total_price' => '100',
        ];
    }

    public function test_an_item_is_stored_without_product_and_variant_and_reads_back_empty_with_its_name(): void
    {
        $item = OrderItem::create($this->itemAttributes($this->order()));

        $fresh = OrderItem::find($item->id);
        $this->assertNull($fresh->catalogue_product_id);
        $this->assertNull($fresh->catalogue_product_variant_id);
        $this->assertNull($fresh->product);
        $this->assertNull($fresh->variant);
        $this->assertSame('Tent Gone 2', $fresh->name_snapshot);

        $raw = DB::table('order_items')->where('id', $item->id)->first();
        $this->assertNull($raw->catalogue_product_id);
        $this->assertNull($raw->catalogue_product_variant_id);
    }

    public function test_a_booking_is_stored_without_a_product_and_its_name_is_reached_through_the_item(): void
    {
        $location = Location::create(['code' => 'ck-loc', 'name' => 'CK', 'role' => LocationRole::Customer, 'address' => 'CK', 'is_active' => true]);
        $booking = RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => null, 'quantity' => 1,
            'date_from' => '2026-10-10', 'date_to' => '2026-10-11', 'billed_days' => 1, 'is_weekend' => false,
            'unit_price' => 1, 'total_price' => 1, 'deposit_amount' => null,
            'status' => BookingStatus::Request, 'channel' => 'site',
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
        ]);
        $item = OrderItem::create($this->itemAttributes($this->order(), [
            'kind' => OrderItemKind::Rental, 'rental_booking_id' => $booking->id, 'name_snapshot' => 'Old tent',
        ]));

        $this->assertNull(RentalBooking::find($booking->id)->catalogue_product_id);
        $this->assertNull(RentalBooking::find($booking->id)->product);
        $this->assertTrue(OrderItem::find($item->id)->rentalBooking->is($booking));
        $this->assertSame('Old tent', OrderItem::find($item->id)->name_snapshot);
    }

    public function test_name_snapshot_is_still_mandatory(): void
    {
        $this->assertFalse($this->column('order_items', 'name_snapshot')['nullable']);

        $attributes = $this->itemAttributes($this->order());
        unset($attributes['name_snapshot']);
        $attributes['kind'] = 'sale';

        $this->expectException(QueryException::class);
        DB::table('order_items')->insert($attributes);
    }

    public function test_name_snapshot_null_is_refused_through_the_model(): void
    {
        $this->expectException(QueryException::class);
        OrderItem::create($this->itemAttributes($this->order(), ['name_snapshot' => null]));
    }

    public function test_only_nullability_changed_the_rest_of_the_shape_is_as_before(): void
    {
        foreach ([['order_items', 'catalogue_product_id'], ['order_items', 'catalogue_product_variant_id'], ['rental_bookings', 'catalogue_product_id']] as [$table, $name]) {
            $column = $this->column($table, $name);
            $this->assertTrue($column['nullable'], "$table.$name nullable");
            $this->assertSame('bigint(20) unsigned', $column['type'], "$table.$name type");
        }

        $fks = fn (string $table) => collect(Schema::getForeignKeys($table))->keyBy(fn ($fk) => $fk['columns'][0]);
        $this->assertSame(['catalogue_products', 'restrict'], [$fks('order_items')['catalogue_product_id']['foreign_table'], $fks('order_items')['catalogue_product_id']['on_delete']]);
        $this->assertSame(['catalogue_product_variants', 'restrict'], [$fks('order_items')['catalogue_product_variant_id']['foreign_table'], $fks('order_items')['catalogue_product_variant_id']['on_delete']]);
        $this->assertSame(['catalogue_products', 'restrict'], [$fks('rental_bookings')['catalogue_product_id']['foreign_table'], $fks('rental_bookings')['catalogue_product_id']['on_delete']]);

        foreach (['order_id', 'kind', 'name_snapshot', 'unit_price', 'quantity', 'total_price'] as $name) {
            $this->assertFalse($this->column('order_items', $name)['nullable'], "order_items.$name stays NOT NULL");
        }
        foreach (['quantity', 'date_from', 'date_to', 'billed_days', 'is_weekend', 'unit_price', 'total_price', 'status', 'channel', 'pickup_location_id', 'return_location_id'] as $name) {
            $this->assertFalse($this->column('rental_bookings', $name)['nullable'], "rental_bookings.$name stays NOT NULL");
        }
    }

    public function test_a_non_empty_key_must_still_point_at_a_real_row(): void
    {
        $this->expectException(QueryException::class);
        OrderItem::create($this->itemAttributes($this->order(), ['catalogue_product_id' => 999999]));
    }
}
