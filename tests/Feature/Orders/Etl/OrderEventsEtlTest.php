<?php

namespace Tests\Feature\Orders\Etl;

use App\Models\User;
use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Orders\Actions\LeaveOrderNote;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Etl\LegacyOrderStates;
use App\Modules\Orders\Etl\OrderImporter;
use App\Modules\Orders\Etl\OrderReconciler;
use App\Modules\Orders\Etl\OrdersImportBlocked;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Orders\FakeLegacyOrderSource;
use Tests\TestCase;

/**
 * P-63, docs/tasks/P-63-order-events-from-log.md. Events from `shop_order_log`:
 * one event per row with a non-empty `action_id`, the creation event
 * corrected in place, the transition optional, the actor never a user. All
 * data is invented; staff contact 900 is a made-up employee.
 */
class OrderEventsEtlTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF = 900;

    protected function setUp(): void
    {
        parent::setUp();
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'p63-10', 'servicing_days' => 1, 'legacy_id' => 10]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'is_available' => true, 'sort' => 0, 'legacy_id' => 100]);
        foreach ([501, 502] as $contact) {
            $client = Client::create(['name' => "Тестовий {$contact}", 'source_site' => ClientSource::Prokat]);
            ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => $contact]);
        }
    }

    /** Order 1 has a full ladder, a comment with HTML and a letter; order 2 is deleted and restored; order 3 has only its creation. */
    private function source(): FakeLegacyOrderSource
    {
        return (new FakeLegacyOrderSource)
            ->addOrder(1, 501, createdAt: '2024-05-01 10:00:00')
            ->addSaleItem(1001, 1, 10, 100)
            ->addLogRow(2001, 1, 'process', 'new', 'processing', self::STAFF, true, null, '2024-05-01 11:00:00')
            ->addLogRow(2002, 1, 'comment', '', '', self::STAFF, true, '<b>вигаданий</b> коментар <script>x</script>', '2024-05-01 11:05:00')
            ->addLogRow(2003, 1, 'pay', 'processing', 'paid', self::STAFF, true, null, '2024-05-01 12:00:00')
            ->addLogRow(2004, 1, 'ship', 'paid', 'shipped', self::STAFF, true, 'вигаданий трек', '2024-05-01 13:00:00')
            ->addLogRow(2005, 1, 'complete', 'shipped', 'completed', self::STAFF, true, null, '2024-05-02 13:00:00')
            ->addLogRow(2006, 1, '', 'completed', 'completed', null, false, '<i class="icon16 email"></i> вигаданий лист', '2024-05-02 13:01:00')
            ->addOrder(2, 502, createdAt: '2024-06-01 10:00:00')
            ->addSaleItem(1002, 2, 10, 100)
            ->addLogRow(2010, 2, 'delete', 'new', 'deleted', self::STAFF, true, null, '2024-06-01 11:00:00')
            ->addLogRow(2011, 2, 'restore', 'deleted', 'new', self::STAFF, true, null, '2024-06-01 11:01:00')
            ->addLogRow(2012, 2, 'edit', 'processing', 'processing', 502, false, null, '2024-06-01 11:02:00')
            ->addOrder(3, 501, createdAt: '2024-07-01 10:00:00')
            ->addSaleItem(1003, 3, 10, 100);
    }

    /** What P-59 left on dev: one creation event per order, `returned`, no legacy id, marker note. */
    private function seedP59Creations(): void
    {
        (new OrderImporter($this->source()))->import();
        DB::table('order_events')->delete();
        foreach (Order::orderBy('id')->get() as $order) {
            DB::table('order_events')->insert([
                'order_id' => $order->id, 'type' => 'create', 'actor_id' => null, 'legacy_actor_id' => null, 'legacy_id' => null,
                'from_status' => null, 'to_status' => 'returned', 'occurred_at' => $order->created_at, 'note' => 'legacy_import',
            ]);
        }
    }

    private function import(?FakeLegacyOrderSource $source = null)
    {
        return (new OrderImporter($source ?? $this->source()))->import();
    }

    private function snapshot(): array
    {
        return [
            'events' => DB::table('order_events')->orderBy('id')->get()->toArray(),
            'orders' => DB::table('orders')->orderBy('id')->get()->toArray(),
        ];
    }

    public function test_only_rows_with_an_action_become_events_and_the_letter_does_not(): void
    {
        $summary = $this->import();

        // 6 + 3 + 1 rows are events (create rows included); the letter 2006 is not
        $this->assertSame(11, OrderEvent::count(), 'creates 3, order 1: 5, order 2: 3');
        $this->assertSame(11, $summary->eventsCreated);
        $this->assertSame(0, OrderEvent::where('legacy_id', 2006)->count());
        $this->assertSame(0, OrderEvent::where('note', 'like', '%email%')->count());
    }

    public function test_a_transition_exists_only_when_states_differ_and_none_is_deleted(): void
    {
        $summary = $this->import();

        $byLegacy = fn (int $id) => OrderEvent::where('legacy_id', $id)->firstOrFail();
        $this->assertSame([OrderStatus::Request, OrderStatus::Processing], [$byLegacy(2001)->from_status, $byLegacy(2001)->to_status]);
        $this->assertSame([OrderStatus::Shipped, OrderStatus::Returned], [$byLegacy(2005)->from_status, $byLegacy(2005)->to_status], 'completed is returned');
        foreach ([2002, 2010, 2011, 2012] as $id) {
            $this->assertNull($byLegacy($id)->from_status, "$id from");
            $this->assertNull($byLegacy($id)->to_status, "$id to: no transition, and deleted is not a status");
        }
        $this->assertSame(OrderEventType::Delete, $byLegacy(2010)->type);
        $this->assertSame(7, $summary->eventsWithTransition, '3 creates, process, pay, ship, complete');
        $this->assertSame(4, $summary->eventsWithoutTransition);
        $this->assertSame(0, OrderEvent::whereNotNull('from_status')->whereNull('to_status')->count());
    }

    public function test_no_event_has_a_user_and_only_employees_have_a_legacy_actor(): void
    {
        $this->import();

        $this->assertSame(0, OrderEvent::whereNotNull('actor_id')->count());
        $this->assertSame(0, DB::table('users')->count(), 'no users are created for historical actors');
        $this->assertSame(self::STAFF, (int) OrderEvent::where('legacy_id', 2001)->value('legacy_actor_id'));
        $this->assertNull(OrderEvent::where('legacy_id', 2012)->value('legacy_actor_id'), 'a client row stays empty');
        $this->assertNull(OrderEvent::where('legacy_id', 100001)->value('legacy_actor_id'), 'the client who made their own order');
        $this->assertSame(7, OrderEvent::whereNotNull('legacy_actor_id')->count(), 'the staff rows: 2001-2005 and 2010-2011');
    }

    public function test_the_marker_is_is_user_not_a_list_of_ids(): void
    {
        $source = $this->source()->addLogRow(2020, 3, 'comment', '', '', 4242, true, null, '2024-07-02 10:00:00');

        $this->import($source);

        $this->assertSame(4242, (int) OrderEvent::where('legacy_id', 2020)->value('legacy_actor_id'));
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $first = $this->import();
        $this->assertSame(11, $first->eventsCreated);
        $before = $this->snapshot();

        $second = $this->import();

        $this->assertSame(0, $second->eventsCreated + $second->eventsUpdated);
        $this->assertSame(11, $second->eventsUnchanged);
        $this->assertSame(0, $second->creationEventsCorrected);
        $this->assertEquals($before, $this->snapshot());
        $this->assertSame(11, OrderEvent::whereNotNull('legacy_id')->distinct()->count('legacy_id'));
    }

    /**
     * P-227. Our rows beside the migrated ones: a manager's note (LeaveOrderNote, P-220/P-222) has
     * a `comment` type, an actor and no `legacy_id`. The importer keys events by `legacy_id` and
     * adopts only `create` rows without one, so a note fits neither set and must outlive any run.
     *
     * @return array<int, array<string, mixed>> the note rows as stored, keyed by order legacy id
     */
    private function leaveNotes(): array
    {
        $manager = User::factory()->fullAccess()->create();
        foreach ([1 => 'клієнт подзвонить у пʼятницю', 3 => 'друга примітка'] as $legacyOrder => $text) {
            (new LeaveOrderNote)(Order::where('legacy_id', $legacyOrder)->sole(), $manager, $text);
        }

        return $this->ourRows();
    }

    private function ourRows(): array
    {
        return DB::table('order_events')->whereNull('legacy_id')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_our_note_on_a_migrated_order_is_the_same_row_after_a_second_import(): void
    {
        $this->import();
        $notes = $this->leaveNotes();
        $this->assertCount(2, $notes, 'the premise: two notes of ours');
        $this->assertNotNull($notes[0]['actor_id'], 'the premise: a note carries its author');
        $this->import();

        $after = $this->ourRows();
        $this->assertCount(2, $after, 'both notes survive');
        foreach ($notes as $i => $note) {
            $this->assertSame($note['id'], $after[$i]['id'], 'the same id');
            $this->assertSame($note['note'], $after[$i]['note'], 'the same text');
            $this->assertSame($note['actor_id'], $after[$i]['actor_id'], 'the same actor');
            $this->assertSame($note['occurred_at'], $after[$i]['occurred_at'], 'the same time');
            $this->assertSame($note['order_id'], $after[$i]['order_id'], 'on the same order');
            $this->assertSame('comment', $after[$i]['type']);
        }
        $this->assertEquals($notes, $after, 'every column of both notes is untouched');
    }

    public function test_a_second_import_beside_our_notes_makes_no_copies_of_anything(): void
    {
        $this->import();
        $this->leaveNotes();
        $before = $this->snapshot();
        $this->assertSame(13, OrderEvent::count(), 'the premise: 11 migrated + 2 ours');

        $second = $this->import();

        $this->assertSame(0, $second->eventsCreated + $second->eventsUpdated);
        $this->assertSame(11, $second->eventsUnchanged, 'only the migrated events are the importer\'s business');
        $this->assertSame(0, $second->creationEventsCorrected);
        $this->assertSame(13, OrderEvent::count(), 'no copy of a note and no copy of a migrated event');
        $this->assertSame(2, OrderEvent::whereNull('legacy_id')->count(), 'our notes are not multiplied');
        $this->assertSame(11, OrderEvent::whereNotNull('legacy_id')->count());
        $this->assertSame(11, OrderEvent::whereNotNull('legacy_id')->distinct()->count('legacy_id'), 'no migrated event twice');
        $this->assertEquals($before, $this->snapshot(), 'orders and events are byte for byte what they were');
    }

    public function test_the_reconciliation_is_green_with_our_notes_before_and_after_the_second_import(): void
    {
        $source = $this->source();
        $this->import($source);
        $this->leaveNotes();

        [$ok, $text] = $this->reconcile($source);
        $this->assertTrue($ok, "before the second run:\n".$text);

        $this->import($source);
        [$ok, $text] = $this->reconcile($source);
        $this->assertTrue($ok, "after the second run:\n".$text);
        $this->assertStringContainsString('подій усього (легасі: action_id <> \'\'): legacy=11 app=11', $text, 'our notes are in no count');
    }

    public function test_our_note_beside_a_p59_creation_event_is_not_taken_for_the_creation(): void
    {
        $this->seedP59Creations();
        $notes = $this->leaveNotesOnP59Orders();

        $summary = $this->import();

        $this->assertSame(3, $summary->creationEventsCorrected, 'the three creation rows are corrected in place');
        $this->assertSame(3, OrderEvent::where('type', 'create')->count());
        $this->assertEquals($notes, DB::table('order_events')->where('type', 'comment')->whereNull('legacy_id')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'the notes are not adopted as creations');
    }

    private function leaveNotesOnP59Orders(): array
    {
        $manager = User::factory()->fullAccess()->create();
        (new LeaveOrderNote)(Order::where('legacy_id', 1)->sole(), $manager, 'примітка до виправлення створення');

        return DB::table('order_events')->where('type', 'comment')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_a_migrated_event_that_lost_its_legacy_id_and_has_an_actor_is_not_hidden_by_the_narrowing(): void
    {
        $source = $this->source();
        $this->import($source);
        $actor = User::factory()->create();
        $this->assertSame(1, DB::table('order_events')->where('legacy_id', 2003)->update(['legacy_id' => null, 'actor_id' => $actor->id]));

        $report = (new OrderReconciler($source))->run();
        $red = collect(preg_grep('/^\[MISMATCH\]/u', $report->lines))->map(fn (string $l) => preg_replace('/: legacy=.*$/u', '', $l))->values()->all();

        $this->assertFalse($report->ok);
        $this->assertContains('[MISMATCH] подій усього (легасі: action_id <> \'\')', $red, 'the event is no longer counted among the migrated');
        $this->assertContains('[MISMATCH] подій із легасі, яких у нас немає за legacy_id (за рядками журналу)', $red);
    }

    public function test_the_p59_creation_events_are_corrected_in_place_not_duplicated(): void
    {
        $this->seedP59Creations();
        $ids = OrderEvent::orderBy('id')->pluck('id')->all();
        $this->assertCount(3, $ids);
        $ordersBefore = DB::table('orders')->orderBy('id')->get()->toArray();

        $summary = $this->import();

        $this->assertSame(3, $summary->creationEventsCorrected);
        $this->assertSame(3, OrderEvent::where('type', 'create')->count(), 'exactly one create event per order');
        $this->assertSame($ids, OrderEvent::where('type', 'create')->orderBy('id')->pluck('id')->all(), 'the same rows');
        $this->assertSame(0, OrderEvent::where('type', 'create')->where('to_status', 'returned')->count());
        $this->assertSame(3, OrderEvent::where('type', 'create')->where('to_status', 'request')->whereNull('from_status')->count());
        $this->assertSame([100001, 100002, 100003], OrderEvent::where('type', 'create')->orderBy('order_id')->pluck('legacy_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame('2024-05-01 10:00:00', OrderEvent::where('legacy_id', 100001)->first()->occurred_at->format('Y-m-d H:i:s'), 'time stays the order\'s own');
        $this->assertSame(11, OrderEvent::count());
        $this->assertSame(0, OrderEvent::where('note', 'legacy_import')->count(), 'P-75: the marker is not kept');
        $this->assertSame(3, OrderEvent::where('type', 'create')->whereNull('note')->whereNotNull('legacy_id')->count());
        $this->assertEquals($ordersBefore, DB::table('orders')->orderBy('id')->get()->toArray(), 'orders are not touched');
        $this->assertSame(3, Order::where('status', OrderStatus::Returned->value)->count());
    }

    public function test_a_fresh_import_writes_no_origin_word_into_any_note(): void
    {
        $this->import();

        $this->assertSame(0, OrderEvent::where('note', 'legacy_import')->count());
        $this->assertSame(0, OrderEvent::whereNull('legacy_id')->count(), 'the origin is legacy_id alone');
        $this->assertSame(3, OrderEvent::where('type', 'create')->whereNull('note')->count());
    }

    public function test_a_late_log_time_does_not_move_the_creation_event(): void
    {
        $source = $this->source()->addLogRow(100001, 1, 'create', '', 'new', 501, false, null, '2024-05-01 10:00:21');

        $this->import($source);

        $this->assertSame('2024-05-01 10:00:00', OrderEvent::where('legacy_id', 100001)->first()->occurred_at->format('Y-m-d H:i:s'));
    }

    public function test_the_note_is_the_legacy_text_byte_for_byte_and_empty_text_is_null(): void
    {
        $this->import();

        $this->assertSame('<b>вигаданий</b> коментар <script>x</script>', OrderEvent::where('legacy_id', 2002)->value('note'));
        $this->assertNull(OrderEvent::where('legacy_id', 2001)->value('note'));
    }

    public function test_an_unknown_action_or_state_stops_the_run_before_anything_is_written(): void
    {
        foreach ([
            fn ($s) => $s->addLogRow(2030, 3, 'teleport', '', '', 501, false),
            fn ($s) => $s->addLogRow(2030, 3, 'process', 'new', 'archived', 501, false),
            fn ($s) => $s->addLogRow(2030, 3, 'comment', '', '', 501, false, str_repeat('я', 256)),
            fn ($s) => $s->removeLogRow(100003),
            fn ($s) => $s->addLogRow(2030, 3, 'create', '', 'new', 501, false),
            fn ($s) => $s->addLogRow(100003, 3, 'create', '', 'processing', 501, false),
        ] as $i => $break) {
            try {
                $this->import($break($this->source()));
                $this->fail("case $i must stop the run");
            } catch (OrdersImportBlocked $e) {
                $this->assertSame(0, Order::count(), "case $i wrote an order");
                $this->assertSame(0, OrderEvent::count(), "case $i wrote an event");
            }
        }
    }

    public function test_a_row_that_left_legacy_is_counted_and_not_deleted(): void
    {
        $this->import();

        $summary = $this->import($this->source()->removeLogRow(2001));

        $this->assertSame(1, $summary->staleEvents);
        $this->assertSame(1, OrderEvent::where('legacy_id', 2001)->count());
    }

    public function test_every_legacy_transition_pair_has_a_known_target(): void
    {
        $pairs = [['', 'new'], ['new', 'processing'], ['processing', 'completed'], ['new', 'completed'], ['processing', 'paid'], ['paid', 'completed'],
            ['processing', 'shipped'], ['shipped', 'completed'], ['new', 'paid'], ['completed', 'processing'], ['new', 'shipped'], ['paid', 'shipped']];
        foreach ($pairs as [$before, $after]) {
            $t = LegacyOrderStates::transition($before, $after);
            $this->assertNotNull($t, "$before > $after");
            $this->assertNotNull($t[1]);
            $this->assertSame($before === '', $t[0] === null);
        }
        foreach ([['new', 'deleted'], ['deleted', 'new'], ['new', 'new']] as [$before, $after]) {
            $this->assertNull(LegacyOrderStates::transition($before, $after), "$before > $after");
        }
        $this->assertSame(OrderStatus::Request, LegacyOrderStates::transition('', 'new')[1]);
    }

    private function reconcile(FakeLegacyOrderSource $source): array
    {
        $report = (new OrderReconciler($source))->run();

        return [$report->ok, implode("\n", $report->lines)];
    }

    public function test_the_reconciler_is_green_on_a_clean_run_and_counts_against_legacy(): void
    {
        $source = $this->source();
        $this->import($source);

        [$ok, $text] = $this->reconcile($source);

        $this->assertTrue($ok, $text);
        $this->assertStringContainsString('подій усього (легасі: action_id <> \'\'): legacy=11 app=11', $text);
        $this->assertStringContainsString('подій type = create (одна на замовлення): legacy=3 app=3', $text);
        $this->assertStringContainsString('подій з legacy_actor_id (співробітники, wa_contact.is_user): legacy=7 app=7', $text);
    }

    public function test_the_expectation_comes_from_legacy_so_a_missing_event_turns_it_red(): void
    {
        $source = $this->source();
        $this->import($source);
        DB::table('order_events')->where('legacy_id', 2003)->delete();

        [$ok, $text] = $this->reconcile($source);

        $this->assertFalse($ok);
        $this->assertMatchesRegularExpression('/\[MISMATCH\] подій усього/u', $text);
        $this->assertStringContainsString('розбіжність, shop_order_log.id: 2003', $text);
    }

    public function test_the_reconciler_still_finds_the_creation_event_by_type_not_by_its_old_shape(): void
    {
        $source = $this->source();
        $this->import($source);
        // the old mark (no actor, no from_status) now fits a comment too: only `type` may say "creation"
        DB::table('order_events')->where('order_id', Order::where('legacy_id', 3)->value('id'))->where('type', 'create')->update(['type' => 'comment', 'to_status' => null]);

        [$ok, $text] = $this->reconcile($source);

        $this->assertFalse($ok);
        $this->assertMatchesRegularExpression('/\[MISMATCH\] замовлень без події створення/u', $text);
    }

    public function test_the_reconciler_goes_red_on_a_creation_event_left_at_returned(): void
    {
        $source = $this->source();
        $this->import($source);
        DB::table('order_events')->where('legacy_id', 100001)->update(['to_status' => 'returned']);

        [, $text] = $this->reconcile($source);

        $this->assertMatchesRegularExpression('/\[MISMATCH\] подій створення з to_status = returned/u', $text);
    }

    public function test_the_reconciler_goes_red_on_a_note_that_lost_its_diacritic(): void
    {
        $source = $this->source()->addLogRow(2040, 3, 'comment', '', '', self::STAFF, true, 'Ñandú вигадана', '2024-07-02 10:00:00');
        $this->import($source);
        DB::table('order_events')->where('legacy_id', 2040)->update(['note' => 'Nandu вигадана']);

        [$ok, $text] = $this->reconcile($source);

        $this->assertFalse($ok);
        $this->assertStringContainsString('розбіжність, shop_order_log.id: 2040', $text);
    }

    public function test_the_reconciler_goes_red_when_an_actor_or_a_status_slipped_in(): void
    {
        $source = $this->source();
        $this->import($source);
        DB::table('order_events')->where('legacy_id', 2001)->update(['legacy_actor_id' => null]);
        DB::table('order_events')->where('legacy_id', 2003)->update(['to_status' => 'shipped']);

        [$ok, $text] = $this->reconcile($source);

        $this->assertFalse($ok);
        $this->assertMatchesRegularExpression('/\[MISMATCH\] подій з legacy_actor_id/u', $text);
        $this->assertMatchesRegularExpression('/\[MISMATCH\]   перехід processing → paid/u', $text);
    }

    public function test_a_letter_that_got_in_turns_the_reconciler_red(): void
    {
        $source = $this->source();
        $this->import($source);
        DB::table('order_events')->where('legacy_id', 2002)->update(['note' => '<i class="icon16 email"></i> x']);

        [, $text] = $this->reconcile($source);

        $this->assertMatchesRegularExpression('/\[MISMATCH\] подій з перенесеного листа/u', $text);
    }
}
