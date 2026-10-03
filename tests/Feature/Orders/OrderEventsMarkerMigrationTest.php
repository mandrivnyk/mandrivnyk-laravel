<?php

namespace Tests\Feature\Orders;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesRealOrder;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-75: the data migration that removes the `legacy_import` word from the
 * `note` of creation events. No RefreshDatabase (as in P-63): the test removes
 * its own rows in tearDown. The rollback goes by `--path`.
 */
class OrderEventsMarkerMigrationTest extends TestCase
{
    use CreatesRealOrder;
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_03_000001_clear_legacy_import_note';

    protected function tearDown(): void
    {
        $this->deleteFixtureOrders();
        Artisan::call('migrate');

        parent::tearDown();
    }

    private function event(int $orderId, array $overrides = []): int
    {
        return DB::table('order_events')->insertGetId(array_merge([
            'order_id' => $orderId, 'type' => 'create', 'actor_id' => null, 'legacy_actor_id' => null, 'legacy_id' => null,
            'from_status' => null, 'to_status' => 'request', 'occurred_at' => '2024-05-01 10:00:00', 'note' => 'legacy_import',
        ], $overrides));
    }

    /** Rows of every shape the migration must tell apart; legacy ids are far from real ones. */
    private function fixtures(): array
    {
        $orderId = $this->realOrderId();

        return [
            'created' => [$this->event($orderId, ['legacy_id' => 9000001, 'legacy_actor_id' => 900]), $this->event($orderId, ['legacy_id' => 9000002])],
            'uncorrected_creation' => $this->event($orderId),
            'real_text_of_a_comment' => $this->event($orderId, ['type' => 'comment', 'to_status' => null, 'legacy_id' => 9000003]),
            'other_creation_note' => $this->event($orderId, ['legacy_id' => 9000004, 'note' => 'вигадана примітка']),
            'order' => $orderId,
        ];
    }

    public function test_it_clears_the_marker_of_creation_events_with_a_legacy_id_and_nothing_else(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([self::MIGRATION]);
        $f = $this->fixtures();
        $before = DB::table('order_events')->where('order_id', $f['order'])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $after = DB::table('order_events')->where('order_id', $f['order'])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertCount(4 + 1, $after);
        $changed = [];
        foreach ($before as $i => $row) {
            if ($row !== $after[$i]) {
                $changed[] = $row['id'];
                $this->assertSame(array_merge($row, ['note' => null]), $after[$i], 'only `note` changes');
            }
        }
        $this->assertSame($f['created'], $changed, 'exactly the creation events that have a legacy_id');
        $this->assertSame('legacy_import', DB::table('order_events')->find($f['uncorrected_creation'])->note, 'a row the import has not corrected is left to the import');
        $this->assertSame('legacy_import', DB::table('order_events')->find($f['real_text_of_a_comment'])->note, 'a comment is not a creation event');
        $this->assertSame('вигадана примітка', DB::table('order_events')->find($f['other_creation_note'])->note);
        $this->assertSame(0, DB::table('order_events')->where('order_id', $f['order'])->whereNotNull('legacy_id')->where('type', 'create')->whereNotNull('note')->where('note', 'legacy_import')->count());
    }

    public function test_rollback_by_path_puts_the_marker_back_on_the_same_rows(): void
    {
        Artisan::call('migrate');
        $f = $this->fixtures();
        DB::table('order_events')->whereIn('id', $f['created'])->update(['note' => null]);

        $this->rollBackMigrationFiles([self::MIGRATION]);

        $this->assertSame(2, DB::table('order_events')->whereIn('id', $f['created'])->where('note', 'legacy_import')->count());
        $this->assertSame('вигадана примітка', DB::table('order_events')->find($f['other_creation_note'])->note, 'a real note is untouched');
        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $this->assertSame(0, DB::table('order_events')->whereIn('id', $f['created'])->whereNotNull('note')->count());
    }

    public function test_running_it_twice_changes_nothing_more(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([self::MIGRATION]);
        $f = $this->fixtures();

        Artisan::call('migrate');
        $once = DB::table('order_events')->where('order_id', $f['order'])->orderBy('id')->get()->toArray();
        $this->rollBackMigrationFiles([self::MIGRATION]);
        DB::table('order_events')->whereIn('id', $f['created'])->update(['note' => 'legacy_import']);
        Artisan::call('migrate');

        $this->assertEquals($once, DB::table('order_events')->where('order_id', $f['order'])->orderBy('id')->get()->toArray());
    }
}
