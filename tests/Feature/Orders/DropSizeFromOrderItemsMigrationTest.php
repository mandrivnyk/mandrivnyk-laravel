<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-540: the migration that drops `order_items.size` proves the column is empty itself, and refuses when
 * it is not. Not `RefreshDatabase`: DDL commits implicitly.
 */
class DropSizeFromOrderItemsMigrationTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const DROP = '2026_10_28_000003_drop_size_from_order_items';

    private const PATH = 'database/migrations/'.self::DROP.'.php';

    private ?int $clientId = null;

    protected function tearDown(): void
    {
        Artisan::call('migrate');
        // No transaction here (DDL commits): the rows this test wrote are removed by hand.
        DB::table('order_items')->whereIn('order_id', DB::table('orders')->where('customer_id', $this->clientId ?? 0)->select('id'))->delete();
        DB::table('orders')->where('customer_id', $this->clientId ?? 0)->delete();
        DB::table('clients')->where('id', $this->clientId ?? 0)->delete();

        parent::tearDown();
    }

    private function migrate(): int
    {
        return Artisan::call('migrate', ['--path' => self::PATH]);
    }

    private function insertItem(?string $size): void
    {
        $this->clientId ??= DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $orderId = DB::table('orders')->insertGetId([
            'customer_id' => $this->clientId, 'site' => 'prokat', 'status' => 'new', 'currency' => 'UAH', 'total_amount' => 0, 'discount_amount' => 0, 'shipping_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_id' => $orderId, 'size' => $size, 'kind' => 'rental', 'name_snapshot' => 'x', 'unit_price' => 0, 'quantity' => 1, 'total_price' => 0,
        ]);
    }

    public function test_it_refuses_while_a_row_holds_a_size_and_drops_the_column_once_none_does(): void
    {
        $this->rollBackMigrationFiles([self::DROP]);
        $this->assertTrue(Schema::hasColumn('order_items', 'size'), 'down() brings the column back');
        $this->assertTrue(collect(Schema::getColumns('order_items'))->firstWhere('name', 'size')['nullable'], 'nullable, as it was');

        // empty strings and nulls are not a size; a text "0" is, and is not read as zero.
        $this->insertItem(null);
        $this->insertItem('');
        $this->insertItem('0');
        try {
            $this->migrate();
            $this->fail('the migration must refuse a filled column');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('filled in 1 row', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('order_items', 'size'), 'nothing was dropped');
        $this->assertSame(3, DB::table('order_items')->count(), 'and no row was touched');

        DB::table('order_items')->where('size', '0')->update(['size' => null]);
        $this->assertSame(0, $this->migrate());
        $this->assertFalse(Schema::hasColumn('order_items', 'size'));
        $this->assertSame(3, DB::table('order_items')->count(), 'dropping the column leaves every row');
    }
}
