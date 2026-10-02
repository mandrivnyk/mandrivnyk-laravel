<?php

namespace Tests\Feature\Orders;

use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * `down()` of the nullable-catalogue-keys migration, by file name. The list is
 * the one file: it is the newest migration touching these three columns and no
 * later migration depends on its shape; the tables it alters are created by
 * earlier files that are not rolled back.
 *
 * No `RefreshDatabase` (DDL commits implicitly in MariaDB); rows made here are
 * deleted in tearDown and the schema is restored.
 */
class OrderCatalogueKeysMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = [
        '2026_10_02_000001_make_order_catalogue_keys_nullable',
    ];

    private const COLUMNS = [
        ['order_items', 'catalogue_product_id'],
        ['order_items', 'catalogue_product_variant_id'],
        ['rental_bookings', 'catalogue_product_id'],
    ];

    protected function tearDown(): void
    {
        DB::table('order_items')->where('name_snapshot', 'like', 'ck-rollback%')->delete();
        DB::table('orders')->where('customer_id', 987654)->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function nullable(string $table, string $column): bool
    {
        return (bool) collect(Schema::getColumns($table))->firstWhere('name', $column)['nullable'];
    }

    private function insertEmptyItem(): void
    {
        $order = Order::firstOrCreate(['customer_id' => 987654], [
            'site' => 'prokat', 'status' => OrderStatus::Request, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '1', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'catalogue_product_id' => null, 'catalogue_product_variant_id' => null,
            'kind' => OrderItemKind::Sale, 'name_snapshot' => 'ck-rollback', 'unit_price' => 1, 'quantity' => 1, 'total_price' => 1,
        ]);
    }

    public function test_rolling_back_and_remigrating_restores_not_null_and_back(): void
    {
        Artisan::call('migrate');
        foreach (self::COLUMNS as [$t, $c]) {
            $this->assertTrue($this->nullable($t, $c), "$t.$c nullable after migrate");
        }

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        foreach (self::COLUMNS as [$t, $c]) {
            $this->assertFalse($this->nullable($t, $c), "$t.$c NOT NULL after rollback");
            $this->assertSame('bigint(20) unsigned', collect(Schema::getColumns($t))->firstWhere('name', $c)['type']);
        }
        $this->assertSame(
            ['catalogue_products', 'catalogue_product_variants'],
            [
                collect(Schema::getForeignKeys('order_items'))->firstWhere('columns', ['catalogue_product_id'])['foreign_table'],
                collect(Schema::getForeignKeys('order_items'))->firstWhere('columns', ['catalogue_product_variant_id'])['foreign_table'],
            ],
            'foreign keys survive the rollback',
        );

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        foreach (self::COLUMNS as [$t, $c]) {
            $this->assertTrue($this->nullable($t, $c), "$t.$c nullable again");
        }
    }

    public function test_rollback_refuses_while_an_empty_key_exists_and_changes_nothing(): void
    {
        Artisan::call('migrate');
        $this->insertEmptyItem();

        try {
            $this->rollBackMigrationFiles(self::MIGRATIONS);
            $this->fail('rollback must refuse with empty keys present');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 order_items rows with empty catalogue_product_id', $e->getMessage());
            $this->assertStringContainsString('1 order_items rows with empty catalogue_product_variant_id', $e->getMessage());
        }

        foreach (self::COLUMNS as [$t, $c]) {
            $this->assertTrue($this->nullable($t, $c), "$t.$c untouched by the refused rollback");
        }
        $this->assertSame(1, DB::table('order_items')->where('name_snapshot', 'ck-rollback')->whereNull('catalogue_product_id')->count(), 'row kept, null not replaced');
    }

    public function test_rollback_succeeds_once_no_key_is_empty(): void
    {
        Artisan::call('migrate');

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        foreach (self::COLUMNS as [$t, $c]) {
            $this->assertFalse($this->nullable($t, $c));
        }
    }
}
