<?php

namespace Tests\Feature\Orders;

use App\Modules\Customers\Models\Client;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * `down()` of the P-70 migration, by file name. The migration is the newest
 * touching `orders` and nothing later depends on its columns.
 *
 * No `RefreshDatabase` (DDL commits implicitly in MariaDB); the client made
 * here is deleted in tearDown and the schema is restored.
 */
class OrderDeliveryMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    // P-368: 000001 of 2026_10_19 hangs its two key columns after these, so it goes back with them (the helper's contract).
    private const MIGRATIONS = ['2026_10_02_000002_add_delivery_to_orders', '2026_10_19_000001_add_directory_keys_to_orders_delivery'];

    private const KEYS = ['delivery_city_ref', 'delivery_branch_ref'];

    private const COLUMNS = ['delivery_method', 'delivery_city', 'delivery_branch_name', 'delivery_branch_address', 'delivery_address'];

    protected function tearDown(): void
    {
        DB::table('clients')->where('phone_key', '000000070')->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_rollback_removes_the_columns_and_migrate_restores_them_and_clients_are_untouched(): void
    {
        Artisan::call('migrate');
        $client = Client::create([
            'name' => 'p70', 'phone' => '+380000000070', 'phone_key' => '000000070',
            'source_site' => 'prokat', 'np_branch' => 'Відділення 1',
        ]);
        $clientColumns = Schema::getColumnListing('clients');
        $orderColumnsBefore = Schema::getColumnListing('orders');
        foreach (self::COLUMNS as $c) {
            $this->assertContains($c, $orderColumnsBefore);
        }

        $this->rollBackMigrationFiles(self::MIGRATIONS);

        $after = Schema::getColumnListing('orders');
        foreach (self::COLUMNS as $c) {
            $this->assertNotContains($c, $after);
        }
        $this->assertSame(array_values(array_diff($orderColumnsBefore, self::COLUMNS, self::KEYS)), $after, 'only the five columns and the two keys are gone');
        $this->assertSame($clientColumns, Schema::getColumnListing('clients'));
        $this->assertSame('Відділення 1', DB::table('clients')->where('id', $client->id)->value('np_branch'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame($orderColumnsBefore, Schema::getColumnListing('orders'), 'same columns in the same order');
        $this->assertSame('Відділення 1', DB::table('clients')->where('id', $client->id)->value('np_branch'));
    }
}
