<?php

namespace Tests\Feature\Orders;

use App\Modules\Orders\Enums\DiscountReason;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-50: structure of orders, order_items, order_events per
 * docs/architecture/order-schema.md. Shape only: keys, nullability, widths,
 * precision, and the columns the document deliberately leaves out.
 */
class OrderSchemaTest extends TestCase
{
    use CreatesRealOrder;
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

    private function onDelete(string $table, string $column): ?string
    {
        $fk = collect(Schema::getForeignKeys($table))->first(fn ($fk) => $fk['columns'][0] === $column);

        return $fk ? strtoupper($fk['on_delete']) : null;
    }

    private function hasIndexOn(string $table, string $column): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn ($i) => $i['columns'][0] === $column);
    }

    public function test_each_table_has_exactly_the_documented_columns(): void
    {
        $expected = [
            'orders' => ['id', 'number', 'site', 'customer_id', 'placed_by_account_id', 'status', 'channel', 'locale', 'pickup_location_id', 'return_location_id', // P-376, P-428
                'currency', 'total_amount', 'discount_amount', 'discount_reason', 'shipping_amount', 'comment',
                'delivery_method', 'delivery_city', 'delivery_branch_name', 'delivery_branch_address', 'delivery_address',
                'delivery_city_ref', 'delivery_branch_ref', // P-368
                'deposit_document_percent', 'deposit_documents', 'deposit_forms', 'deposit_custom_amount', 'deposit_custom_note', // P-149
                'legacy_id', 'created_at', 'updated_at'],
            'order_items' => ['id', 'order_id', 'catalogue_product_id', 'catalogue_product_variant_id',
                'size', // P-518
                'rental_booking_id', 'kind', 'name_snapshot', 'unit_price', 'quantity', 'total_price', 'legacy_id'],
            'order_events' => ['id', 'order_id', 'type', 'actor_id', 'legacy_actor_id', 'from_status', 'to_status', 'occurred_at', 'note', 'legacy_id'],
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
            'order_events' => ['type', 'from_status', 'to_status'],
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
            'orders' => ['channel', 'locale', 'placed_by_account_id', 'pickup_location_id', 'return_location_id', 'discount_reason', 'comment', 'legacy_id',
                'delivery_method', 'delivery_city', 'delivery_branch_name', 'delivery_branch_address', 'delivery_address', 'number',
                'delivery_city_ref', 'delivery_branch_ref', // P-368
                'deposit_document_percent', 'deposit_documents', 'deposit_forms', 'deposit_custom_amount', 'deposit_custom_note'],
            'order_items' => ['catalogue_product_id', 'catalogue_product_variant_id', 'size', 'rental_booking_id', 'legacy_id'], // size: P-518
            'order_events' => ['legacy_actor_id', 'actor_id', 'from_status', 'to_status', 'note', 'legacy_id'],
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

    /**
     * P-50 pinned this column BARE on purpose (`..._has_an_index_and_no_foreign_key`):
     * the clients table did not exist yet, and a key to nothing cannot be created.
     * P-54 created the table and P-62 added the key, so the test now pins the
     * decision that replaced it: RESTRICT, because an order without a customer
     * does not exist and deleting a client must not wipe rental history.
     */
    public function test_customer_id_is_a_restrict_foreign_key_to_clients(): void
    {
        $this->assertSame('clients', $this->foreignKeys('orders')['customer_id'] ?? null);
        $this->assertSame('RESTRICT', $this->onDelete('orders', 'customer_id'));
        $this->assertTrue($this->hasIndexOn('orders', 'customer_id'));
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
        // P-63: order_events gained legacy_id (the log row id), unique rather than merely indexed
        $this->assertTrue($this->columns('order_events')['legacy_id']['nullable']);
    }

    public function test_the_columns_the_document_rejects_are_absent(): void
    {
        foreach (['is_paid', 'paid_at', 'payment_source', 'transaction_id', 'expires_at', 'deposit_amount', 'manager_id'] as $name) {
            $this->assertFalse(Schema::hasColumn('orders', $name), "orders.$name must not exist");
        }
    }

    /**
     * P-50 asserted these two had NO foreign key (`test_the_other_tables_still_have_no_order_foreign_key`),
     * a deliberate decision while `orders` did not exist. P-62 replaced it: both
     * are real keys with CASCADE, because a booking or a deposit without its
     * order means nothing.
     */
    public function test_booking_and_deposit_order_id_are_cascade_foreign_keys(): void
    {
        foreach (['rental_bookings', 'deposits'] as $table) {
            $this->assertSame('orders', $this->foreignKeys($table)['order_id'] ?? null, $table);
            $this->assertSame('CASCADE', $this->onDelete($table, 'order_id'), $table);
            $this->assertTrue($this->hasIndexOn($table, 'order_id'), "$table order_id index");
        }
    }

    public function test_money_survives_four_places_through_the_model(): void
    {
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $this->realClientId(), 'status' => OrderStatus::Request, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '1234.5678', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);

        $this->assertSame('1234.5678', $order->fresh()->total_amount);
        $this->assertSame(OrderStatus::Request, $order->fresh()->status);
        $this->assertNull($order->fresh()->discount_reason);
        $this->assertSame(1, DB::table('orders')->count());
    }
}
