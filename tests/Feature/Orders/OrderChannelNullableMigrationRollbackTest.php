<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-221: `down()` of the nullable-channel migration, by file name through `--path`.
 * Refuses while an order or a booking has no channel, since NOT NULL would need a
 * placeholder. No `RefreshDatabase` (DDL commits implicitly in MariaDB).
 */
class OrderChannelNullableMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATIONS = ['2026_10_11_000001_make_order_channel_nullable'];

    protected function tearDown(): void
    {
        $ids = DB::table('clients')->where('name', 'p221-rb')->pluck('id');
        DB::table('orders')->whereIn('customer_id', $ids)->delete();
        DB::table('clients')->whereIn('id', $ids)->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function nullable(string $table): bool
    {
        return (bool) collect(Schema::getColumns($table))->firstWhere('name', 'channel')['nullable'];
    }

    public function test_rolling_back_and_remigrating_restores_not_null_and_back(): void
    {
        Artisan::call('migrate');
        $this->assertTrue($this->nullable('orders'));
        $this->assertTrue($this->nullable('rental_bookings'));

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertFalse($this->nullable('orders'));
        $this->assertFalse($this->nullable('rental_bookings'));

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue($this->nullable('orders'));
        $this->assertTrue($this->nullable('rental_bookings'));
    }

    public function test_rollback_refuses_while_an_order_has_no_channel_and_changes_nothing(): void
    {
        Artisan::call('migrate');
        $client = \App\Modules\Customers\Models\Client::create(['name' => 'p221-rb', 'phone' => '+380500000221', 'phone_key' => '500000221', 'source_site' => 'prokat']);
        DB::table('orders')->insert([
            'customer_id' => $client->id, 'site' => 'prokat', 'status' => 'processing', 'channel' => null, 'currency' => 'UAH',
            'total_amount' => 0, 'discount_amount' => 0, 'shipping_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            $this->rollBackMigrationFiles(self::MIGRATIONS);
            $this->fail('rollback must refuse with an order without a channel');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 orders rows', $e->getMessage());
        }

        $this->assertTrue($this->nullable('orders'));
        $this->assertSame(1, DB::table('orders')->where('customer_id', $client->id)->whereNull('channel')->count());
    }

    /** P-221: imported orders keep their channel through the migration both ways. */
    public function test_an_imported_order_keeps_its_channel_through_down_and_up(): void
    {
        Artisan::call('migrate');
        $client = \App\Modules\Customers\Models\Client::create(['name' => 'p221-rb', 'phone' => '+380500000221', 'phone_key' => '500000221', 'source_site' => 'prokat']);
        $id = DB::table('orders')->insertGetId([
            'customer_id' => $client->id, 'site' => 'prokat', 'status' => 'processing', 'channel' => 'phone', 'currency' => 'UAH',
            'total_amount' => 0, 'discount_amount' => 0, 'shipping_amount' => 0, 'legacy_id' => 9900221, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->rollBackMigrationFiles(self::MIGRATIONS);
        $this->assertSame('phone', DB::table('orders')->where('id', $id)->value('channel'));
        Artisan::call('migrate');
        $this->assertSame('phone', DB::table('orders')->where('id', $id)->value('channel'));
    }
}
