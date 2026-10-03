<?php

namespace Tests\Feature\Orders;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-63: the migration that turns `order_events` from "a transition" into "an
 * action with an optional transition". No RefreshDatabase: DDL commits
 * implicitly in MariaDB, so the test restores the schema and removes its own
 * rows in tearDown. The rollback goes by `--path`, not `--step` (P-49).
 */
class OrderEventsMigrationTest extends TestCase
{
    use CreatesRealOrder;
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_02_000005_extend_order_events';

    protected function tearDown(): void
    {
        // rows first: a refused migration leaves its offending row behind, and `migrate` would refuse again
        $this->deleteFixtureOrders();
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function event(int $orderId, array $overrides = []): array
    {
        return array_merge([
            'order_id' => $orderId, 'type' => 'comment', 'from_status' => null, 'to_status' => null,
            'occurred_at' => '2024-05-01 10:00:00', 'note' => null,
        ], $overrides);
    }

    public function test_the_check_forbids_a_from_status_without_a_target(): void
    {
        Artisan::call('migrate');
        $orderId = $this->realOrderId();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/order_events_transition_has_target|CONSTRAINT/');

        DB::table('order_events')->insert($this->event($orderId, ['from_status' => 'request', 'to_status' => null]));
    }

    public function test_the_check_lets_the_allowed_shapes_through(): void
    {
        Artisan::call('migrate');
        $orderId = $this->realOrderId();

        $allowed = [
            'no transition at all' => ['type' => 'comment', 'from_status' => null, 'to_status' => null],
            'creation: a target without a source' => ['type' => 'create', 'from_status' => null, 'to_status' => 'request'],
            'a full transition' => ['type' => 'process', 'from_status' => 'request', 'to_status' => 'processing'],
        ];
        foreach ($allowed as $label => $row) {
            DB::table('order_events')->insert($this->event($orderId, $row));
            $this->assertTrue(true, $label);
        }

        $this->assertSame(3, DB::table('order_events')->where('order_id', $orderId)->count());
    }

    public function test_legacy_id_is_unique(): void
    {
        Artisan::call('migrate');
        $orderId = $this->realOrderId();
        DB::table('order_events')->insert($this->event($orderId, ['legacy_id' => 77]));

        $this->expectException(QueryException::class);
        DB::table('order_events')->insert($this->event($orderId, ['legacy_id' => 77]));
    }

    public function test_the_columns_have_the_documented_shape(): void
    {
        Artisan::call('migrate');
        $columns = collect(Schema::getColumns('order_events'))->keyBy('name');

        $this->assertSame('varchar(16)', $columns['type']['type']);
        $this->assertFalse($columns['type']['nullable']);
        $this->assertNull($columns['type']['default']);
        $this->assertTrue($columns['to_status']['nullable']);
        $this->assertTrue($columns['legacy_id']['nullable']);
        $this->assertTrue($columns['legacy_actor_id']['nullable']);
        $this->assertTrue($columns['actor_id']['nullable']);
        $this->assertFalse($columns['order_id']['nullable']);
        $unique = collect(Schema::getIndexes('order_events'))->first(fn ($i) => $i['columns'] === ['legacy_id']);
        $this->assertTrue($unique['unique']);
    }

    public function test_rollback_and_remigrating_restore_the_shape_and_fix_the_creation_rows(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([self::MIGRATION]);

        foreach (['type', 'legacy_id', 'legacy_actor_id'] as $column) {
            $this->assertFalse(Schema::hasColumn('order_events', $column), "$column must be gone after rollback");
        }
        $toStatus = collect(Schema::getColumns('order_events'))->firstWhere('name', 'to_status');
        $this->assertFalse($toStatus['nullable'], 'the old shape demands a to_status again');

        // two creation events as P-59 wrote them: no actor, no from_status, returned, the marker note
        $orders = [$this->realOrderId(), $this->realOrderId()];
        foreach ($orders as $id) {
            DB::table('order_events')->insert([
                'order_id' => $id, 'actor_id' => null, 'from_status' => null, 'to_status' => 'returned',
                'occurred_at' => '2024-05-01 10:00:00', 'note' => 'legacy_import',
            ]);
        }

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $rows = DB::table('order_events')->whereIn('order_id', $orders)->get();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame('create', $row->type);
            $this->assertSame('request', $row->to_status);
            $this->assertNull($row->from_status);
            $this->assertNull($row->legacy_id);
            $this->assertNull($row->legacy_actor_id);
            $this->assertSame('legacy_import', $row->note, 'the existing note is not rewritten');
            $this->assertSame('2024-05-01 10:00:00', $row->occurred_at, 'the order\'s own time is not touched');
        }
        $this->assertSame(0, DB::table('orders')->where('status', '<>', 'request')->whereIn('id', $orders)->count(), 'orders are not touched');

        // and back: the creation events get `returned` again, nothing else is invented
        $this->rollBackMigrationFiles([self::MIGRATION]);
        $this->assertSame(2, DB::table('order_events')->whereIn('order_id', $orders)->where('to_status', 'returned')->count());
    }

    public function test_it_refuses_to_relabel_a_row_that_is_not_a_creation_event(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([self::MIGRATION]);
        $orderId = $this->realOrderId();
        DB::table('order_events')->insert([
            'order_id' => $orderId, 'actor_id' => null, 'from_status' => 'request', 'to_status' => 'paid',
            'occurred_at' => '2024-05-01 10:00:00', 'note' => null,
        ]);

        try {
            Artisan::call('migrate');
            $this->fail('the migration must refuse');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not P-59 creation events', $e->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('order_events', 'type'), 'nothing was changed');
        $this->assertSame(1, DB::table('order_events')->where('order_id', $orderId)->where('to_status', 'paid')->count(), 'the row was not touched');
    }

    /**
     * P-75: at this point in history `legacy_id` does not exist, so the guard
     * keeps recognising a P-59 row by its shape and its marker note. A row
     * that has the shape but not the marker is still somebody else's.
     */
    public function test_it_still_refuses_a_row_that_has_the_shape_but_not_the_p59_marker(): void
    {
        foreach ([null, 'вигадана примітка'] as $note) {
            Artisan::call('migrate');
            $this->rollBackMigrationFiles([self::MIGRATION]);
            $orderId = $this->realOrderId();
            DB::table('order_events')->insert([
                'order_id' => $orderId, 'actor_id' => null, 'from_status' => null, 'to_status' => 'returned',
                'occurred_at' => '2024-05-01 10:00:00', 'note' => $note,
            ]);

            try {
                Artisan::call('migrate');
                $this->fail('the migration must refuse a row without the marker');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('not P-59 creation events', $e->getMessage());
            }

            $this->assertFalse(Schema::hasColumn('order_events', 'type'), 'nothing was changed');
            DB::table('order_events')->where('order_id', $orderId)->delete();
        }
    }
}
