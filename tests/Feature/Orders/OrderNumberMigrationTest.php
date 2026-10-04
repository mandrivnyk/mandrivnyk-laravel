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

    /** P-100: makes the column nullable; tied to the file above, so it goes down with it. */
    private const NULLABLE = '2026_10_04_000011_make_order_number_nullable';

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
        $this->rollBackMigrationFiles([self::NULLABLE, self::MIGRATION]);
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

        $this->rollBackMigrationFiles([self::NULLABLE, self::MIGRATION]);
        $this->assertFalse(Schema::hasColumn('orders', 'number'));
        $this->assertSame($before, DB::table('orders')->whereIn('id', [$a, $b, $ours])->orderBy('id')->get(['id', 'legacy_id'])->map(fn ($r) => (array) $r)->all());
    }

    /**
     * P-99: a migration is a record of what happened and does not read live
     * code. Comments are stripped by the tokenizer, so the docblock may explain.
     */
    public function test_the_migration_refers_to_no_class_of_the_application(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::MIGRATION.'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        $this->assertStringNotContainsString('App\\', $code);
        $this->assertStringNotContainsString('FIRST_OWN_NUMBER', $code);
        $this->assertDoesNotMatchRegularExpression('/\bOrder\s*::/', $code);
        $this->assertStringContainsString('2048', $code, 'the first own number is a literal in the migration (a record of what happened, P-99)');
    }

    /**
     * P-99: on a table with no legacy numbers the first order of ours gets 2048
     * from the migration itself, whatever `Order::FIRST_OWN_NUMBER` says today.
     */
    public function test_the_migration_alone_starts_our_numbering_at_2048(): void
    {
        $this->deleteFixtureOrders();
        $this->assertSame(0, DB::table('orders')->count(), 'precondition: no other orders in the test database');

        $this->rollBackMigrationFiles([self::NULLABLE, self::MIGRATION]);
        $ours = $this->bareOrder(null);
        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $this->assertSame(2048, (int) DB::table('orders')->where('id', $ours)->value('number'));
    }

    /**
     * P-100: the column turns nullable, the unique index stays, and the file is
     * rolled back by `--path`. The rollback restores NOT NULL, so it needs the
     * orders without a number gone first (it does not invent numbers).
     */
    public function test_the_nullable_migration_keeps_the_unique_index_and_rolls_back(): void
    {
        Artisan::call('migrate');
        $nullable = fn (): bool => collect(Schema::getColumns('orders'))->firstWhere('name', 'number')['nullable'];
        $unique = fn (): bool => collect(Schema::getIndexes('orders'))->contains(fn ($i) => $i['columns'] === ['number'] && $i['unique']);

        $this->assertTrue($nullable());
        $this->assertTrue($unique());

        $one = $this->bareOrder(null);
        $two = $this->bareOrder(null);
        $this->assertSame(2, DB::table('orders')->whereIn('id', [$one, $two])->whereNull('number')->count(), 'two orders without a number both stored');

        $this->deleteFixtureOrders();
        $this->rollBackMigrationFiles([self::NULLABLE]);
        $this->assertFalse($nullable());
        $this->assertTrue($unique());

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertTrue($nullable());
        $this->assertTrue($unique());
    }
}
