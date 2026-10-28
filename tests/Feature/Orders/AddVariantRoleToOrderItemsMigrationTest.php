<?php

namespace Tests\Feature\Orders;

use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderItemVariantRole;
use App\Modules\Rental\Enums\VariantCondition;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-542: the migration that adds `order_items.variant_role` fills the history from the data, by the rule the
 * application writes with, and touches no `catalogue_product_variant_id`. Not `RefreshDatabase`: DDL commits.
 */
class AddVariantRoleToOrderItemsMigrationTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const ADD = '2026_10_28_000004_add_variant_role_to_order_items';

    private const PATH = 'database/migrations/'.self::ADD.'.php';

    private ?int $clientId = null;

    private ?int $productId = null;

    protected function tearDown(): void
    {
        Artisan::call('migrate');
        DB::table('order_items')->whereIn('order_id', DB::table('orders')->where('customer_id', $this->clientId ?? 0)->select('id'))->delete();
        DB::table('orders')->where('customer_id', $this->clientId ?? 0)->delete();
        DB::table('clients')->where('id', $this->clientId ?? 0)->delete();
        DB::table('catalogue_product_variants')->where('catalogue_product_id', $this->productId ?? 0)->delete();
        DB::table('catalogue_products')->where('id', $this->productId ?? 0)->delete();

        parent::tearDown();
    }

    private function variant(string $condition): int
    {
        $this->productId ??= DB::table('catalogue_products')->insertGetId(['slug' => 'p542-m', 'servicing_days' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('catalogue_product_variants')->insertGetId([
            'catalogue_product_id' => $this->productId, 'condition' => $condition, 'is_available' => true, 'sort' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function item(string $kind, ?int $variantId): int
    {
        $this->clientId ??= DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $orderId = DB::table('orders')->insertGetId([
            'customer_id' => $this->clientId, 'site' => 'prokat', 'status' => 'new', 'currency' => 'UAH', 'total_amount' => 0, 'discount_amount' => 0, 'shipping_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('order_items')->insertGetId([
            'order_id' => $orderId, 'catalogue_product_variant_id' => $variantId, 'kind' => $kind, 'name_snapshot' => 'x', 'unit_price' => 0, 'quantity' => 1, 'total_price' => 0,
        ]);
    }

    public function test_the_history_is_filled_from_the_data_and_no_link_moves(): void
    {
        $this->rollBackMigrationFiles([self::ADD]);
        $this->assertFalse(Schema::hasColumn('order_items', 'variant_role'), 'down() takes the column away');

        $new = $this->variant('new');
        $used = $this->variant('used');
        $ids = [
            'rental-new' => $this->item('rental', $new),
            'rental-used' => $this->item('rental', $used),
            'sale-new' => $this->item('sale', $new),
            'sale-used' => $this->item('sale', $used),
            'rental-none' => $this->item('rental', null),
            'sale-none' => $this->item('sale', null),
        ];
        $before = DB::table('order_items')->orderBy('id')->pluck('catalogue_product_variant_id', 'id')->all();

        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::PATH]));

        $role = fn (string $key) => DB::table('order_items')->where('id', $ids[$key])->value('variant_role');
        $this->assertSame('wish', $role('rental-new'));
        $this->assertSame('piece', $role('rental-used'));
        $this->assertSame('piece', $role('sale-new'));
        $this->assertSame('piece', $role('sale-used'));
        $this->assertNull($role('rental-none'));
        $this->assertNull($role('sale-none'));
        $this->assertSame($before, DB::table('order_items')->orderBy('id')->pluck('catalogue_product_variant_id', 'id')->all(), 'no link of any row changed');
        $this->assertSame(
            DB::table('order_items')->whereNotNull('catalogue_product_variant_id')->count(),
            DB::table('order_items')->whereNotNull('variant_role')->count(),
            'every line with a variant has a role, every line without one has none',
        );
    }

    public function test_the_sql_rule_and_the_application_rule_are_one_rule(): void
    {
        $this->assertSame(OrderItemVariantRole::Wish, OrderItemVariantRole::for(OrderItemKind::Rental, VariantCondition::New));
        $this->assertSame(OrderItemVariantRole::Piece, OrderItemVariantRole::for(OrderItemKind::Rental, VariantCondition::Used));
        $this->assertSame(OrderItemVariantRole::Piece, OrderItemVariantRole::for(OrderItemKind::Sale, VariantCondition::New));
        $this->assertSame(OrderItemVariantRole::Piece, OrderItemVariantRole::for(OrderItemKind::Sale, VariantCondition::Used));
    }
}
