<?php

namespace Tests\Feature\Orders;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-98: the migration fills `number` from `legacy_id` for migrated orders and
 * continues the numbering for ours; `id` and `legacy_id` are not touched. No
 * RefreshDatabase (as P-75): the test removes its own rows. The rollback names
 * the file with `--path`.
 */
class OrderNumberMigrationTest extends TestCase
{
    use CreatesRealOrder;
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_04_000010_add_number_to_orders_table';

    protected function tearDown(): void
    {
        Artisan::call('migrate');
        $this->deleteFixtureOrders();

        parent::tearDown();
    }

    private function bareOrder(?int $legacyId): int
    {
        return DB::table('orders')->insertGetId([
            'site' => 'prokat', 'customer_id' => $this->realClientId(), 'status' => 'request', 'channel' => 'site',
            'currency' => 'UAH', 'total_amount' => 1, 'discount_amount' => 0, 'shipping_amount' => 0, 'legacy_id' => $legacyId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_migration_copies_legacy_id_into_number_and_continues_for_ours_and_rolls_back(): void
    {
        $this->rollBackMigrationFiles([self::MIGRATION]);
        $this->assertFalse(Schema::hasColumn('orders', 'number'));

        // Their ids are small, their legacy ids large: the two never coincide.
        $a = $this->bareOrder(9002047);
        $b = $this->bareOrder(9001500);
        $ours = $this->bareOrder(null);
        $before = DB::table('orders')->whereIn('id', [$a, $b, $ours])->orderBy('id')->get(['id', 'legacy_id'])->map(fn ($r) => (array) $r)->all();

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $rows = DB::table('orders')->whereIn('id', [$a, $b, $ours])->orderBy('id')->get()->keyBy('id');
        $this->assertSame(9002047, (int) $rows[$a]->number);
        $this->assertSame(9001500, (int) $rows[$b]->number);
        $this->assertSame(9002048, (int) $rows[$ours]->number, 'an order of ours continues after the largest number present');
        $this->assertNotSame((int) $rows[$a]->id, (int) $rows[$a]->number);
        $this->assertSame($before, DB::table('orders')->whereIn('id', [$a, $b, $ours])->orderBy('id')->get(['id', 'legacy_id'])->map(fn ($r) => (array) $r)->all(), 'id and legacy_id are untouched');

        try {
            DB::table('orders')->where('id', $b)->update(['number' => 9002047]);
            $this->fail('number must be unique');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->rollBackMigrationFiles([self::MIGRATION]);
        $this->assertFalse(Schema::hasColumn('orders', 'number'));
        $this->assertSame($before, DB::table('orders')->whereIn('id', [$a, $b, $ours])->orderBy('id')->get(['id', 'legacy_id'])->map(fn ($r) => (array) $r)->all());
    }
}
