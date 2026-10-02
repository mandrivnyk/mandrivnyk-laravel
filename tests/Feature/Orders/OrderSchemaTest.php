<?php

namespace Tests\Feature\Orders;

use App\Modules\Orders\Enums\DiscountReason;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P-50: structure of orders, order_items, order_events per
 * docs/architecture/order-schema.md. Shape only: keys, nullability, widths,
 * precision, and the columns the document deliberately leaves out.
 */
class OrderSchemaTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array<string, mixed>> */
    private function columns(string $table): array
    {
        return collect(Schema::getColumns($table))->keyBy('name')->all();
    }

    /** @return array<string, string> local column => referenced table */
    private function foreignKeys(string $table): array
    {
        return collect(Schema::getForeignKeys($table))
            ->mapWithKeys(fn ($fk) => [$fk['columns'][0] => $fk['foreign_table']])
            ->all();
    }

    private function hasIndexOn(string $table, string $column): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn ($i) => $i['columns'][0] === $column);
    }

    public function test_each_table_has_exactly_the_documented_columns(): void
    {
        $expected = [
            'orders' => ['id', 'site', 'customer_id', 'status', 'channel', 'pickup_location_id', 'return_location_id',
                'currency', 'total_amount', 'discount_amount', 'discount_reason', 'shipping_amount', 'comment',
                'delivery_method', 'delivery_city', 'delivery_branch_name', 'delivery_branch_address', 'delivery_address',
                'legacy_id', 'created_at', 'updated_at'],
            'order_items' => ['id', 'order_id', 'catalogue_product_id', 'catalogue_product_variant_id',
                'rental_booking_id', 'kind', 'name_snapshot', 'unit_price', 'quantity', 'total_price', 'legacy_id'],
            'order_events' => ['id', 'order_id', 'actor_id', 'from_status', 'to_status', 'occurred_at', 'note'],
        ];

        foreach ($expected as $table => $names) {
            $actual = array_keys($this->columns($table));
            sort($names);
            sort($actual);
            $this->assertSame($names, $actual, "$table columns");
        }
    }

    public function test_money_is_four_places_and_quantity_three(): void
    {
        foreach (['total_amount', 'discount_amount', 'shipping_amount'] as $name) {
            $this->assertSame('decimal(15,4)', $this->columns('orders')[$name]['type'], $name);
        }
        foreach (['unit_price', 'total_price'] as $name) {
            $this->assertSame('decimal(15,4)', $this->columns('order_items')[$name]['type'], $name);
        }
        $this->assertSame('decimal(15,3)', $this->columns('order_items')['quantity']['type']);
    }

    public function test_code_columns_are_varchar_16_and_never_a_database_enum(): void
    {
        $codes = [
            'orders' => ['site', 'status', 'channel', 'discount_reason'],
            'order_items' => ['kind'],
            'order_events' => ['from_status', 'to_status'],
        ];
        foreach ($codes as $table => $names) {
            foreach ($names as $name) {
                $this->assertSame('varchar(16)', $this->columns($table)[$name]['type'], "$table.$name");
            }
        }
        $this->assertSame('varchar(3)', $this->columns('orders')['currency']['type']);
    }

    public function test_every_status_code_fits_the_column(): void
    {
        foreach (OrderStatus::cases() as $case) {
            $this->assertLessThanOrEqual(16, strlen($case->value));
        }
        foreach (OrderChannel::cases() as $case) {
            $this->assertLessThanOrEqual(16, strlen($case->value));
        }
        foreach (DiscountReason::cases() as $case) {
            $this->assertLessThanOrEqual(16, strlen($case->value));
        }
    }

    public function test_nullability_matches_the_document(): void
    {
        $nullable = [
            'orders' => ['pickup_location_id', 'return_location_id', 'discount_reason', 'comment', 'legacy_id',
                'delivery_method', 'delivery_city', 'delivery_branch_name', 'delivery_branch_address', 'delivery_address'],
            'order_items' => ['catalogue_product_id', 'catalogue_product_variant_id', 'rental_booking_id', 'legacy_id'],
            'order_events' => ['actor_id', 'from_status', 'note'],
        ];
        foreach ($nullable as $table => $names) {
            foreach ($this->columns($table) as $name => $column) {
                if (in_array($name, ['created_at', 'updated_at'], true)) {
                    continue; // Laravel's timestamps() are nullable by convention
                }
                $this->assertSame(in_array($name, $names, true), $column['nullable'], "$table.$name nullable");
            }
        }
    }

    public function test_customer_id_has_an_index_and_no_foreign_key(): void
    {
        $this->assertTrue($this->hasIndexOn('orders', 'customer_id'));
        $this->assertArrayNotHasKey('customer_id', $this->foreignKeys('orders'));
        $this->assertStringContainsString('bigint', $this->columns('orders')['customer_id']['type']);
        $this->assertStringContainsString('unsigned', $this->columns('orders')['customer_id']['type']);
    }

    public function test_item_and_event_order_id_are_real_foreign_keys(): void
    {
        $this->assertSame('orders', $this->foreignKeys('order_items')['order_id'] ?? null);
        $this->assertSame('orders', $this->foreignKeys('order_events')['order_id'] ?? null);
        $this->assertSame('users', $this->foreignKeys('order_events')['actor_id'] ?? null);
        $this->assertSame('rental_bookings', $this->foreignKeys('order_items')['rental_booking_id'] ?? null);
    }

    public function test_legacy_id_is_nullable_and_indexed_where_legacy_has_the_data(): void
    {
        foreach (['orders', 'order_items'] as $table) {
            $this->assertTrue($this->columns($table)['legacy_id']['nullable']);
            $this->assertTrue($this->hasIndexOn($table, 'legacy_id'), "$table legacy_id index");
        }
        $this->assertFalse(Schema::hasColumn('order_events', 'legacy_id'));
    }

    public function test_the_columns_the_document_rejects_are_absent(): void
    {
        foreach (['is_paid', 'paid_at', 'payment_source', 'transaction_id', 'expires_at', 'deposit_amount', 'manager_id'] as $name) {
            $this->assertFalse(Schema::hasColumn('orders', $name), "orders.$name must not exist");
        }
    }

    public function test_the_other_tables_still_have_no_order_foreign_key(): void
    {
        $this->assertArrayNotHasKey('order_id', $this->foreignKeys('rental_bookings'));
        $this->assertArrayNotHasKey('order_id', $this->foreignKeys('deposits'));
    }

    public function test_money_survives_four_places_through_the_model(): void
    {
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => 7, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '1234.5678', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);

        $this->assertSame('1234.5678', $order->fresh()->total_amount);
        $this->assertSame(OrderStatus::Request, $order->fresh()->status);
        $this->assertNull($order->fresh()->discount_reason);
        $this->assertSame(1, DB::table('orders')->count());
    }
}
