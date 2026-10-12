<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\LeaveOrderNote;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

/**
 * docs/tasks/P-220-the-manager-cannot-leave-a-note.md: a manager's note in the
 * journal. The main path is a real press over HTTP (the page is fetched, the
 * Livewire snapshot posted back), the way OrderTransitionButtonsTest does it.
 */
class OrderNoteTest extends TestCase
{
    use RefreshDatabase;

    private function order(?int $legacyId = null): Order
    {
        $client = Client::create(['name' => 'Запис Клієнт', 'phone' => '+38 (050) 100-20-31', 'phone_key' => '501002031', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
            'legacy_id' => $legacyId,
        ]);
    }

    private function manager(string $name = 'Менеджер Запису'): User
    {
        return User::factory()->fullAccess()->create(['name' => $name]);
    }

    private function snapshotOf(string $html, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m);
        foreach ($m[1] as $raw) {
            $snapshot = html_entity_decode($raw, ENT_QUOTES);
            if (str_ends_with(json_decode($snapshot, true)['memo']['name'], $component)) {
                return $snapshot;
            }
        }
        $this->fail("no Livewire snapshot of {$component} on the page");
    }

    private function lw(string $snapshot, array $calls, array $updates = []): array
    {
        $response = $this->withHeaders(['X-Livewire' => 'true'])->postJson(
            app('livewire')->getUpdateUri(),
            ['components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => $calls]]],
        )->assertOk();
        $component = $response->json('components.0');

        return ['snapshot' => $component['snapshot'], 'html' => $component['effects']['html'] ?? '', 'raw' => $response->getContent()];
    }

    /** Presses the button over HTTP: mount the action, type the text, confirm. */
    private function press(Order $order, ?string $text): array
    {
        $html = $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        $mounted = $this->lw($this->snapshotOf($html, 'ViewOrder'), [['path' => '', 'method' => 'mountAction', 'params' => ['leaveNote', [], []]]]);

        return $this->lw(
            $mounted['snapshot'],
            [['path' => '', 'method' => 'callMountedAction', 'params' => [[]]]],
            $text === null ? [] : ['mountedActions.0.data.text' => $text],
        );
    }

    private function text(string $html): string
    {
        return preg_replace('/\s+/u', ' ', trim(strip_tags(html_entity_decode($html, ENT_QUOTES))));
    }

    private function body(Order $order): string
    {
        return $this->text($this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent());
    }

    private function eventCount(): int
    {
        return OrderEvent::count();
    }

    public function test_a_press_stores_the_note_with_the_actor_and_the_time_and_the_journal_shows_it_at_once(): void
    {
        $order = $this->order();
        $manager = $this->manager();
        $this->actingAs($manager);

        $result = $this->press($order, '  клієнт подзвонить у пʼятницю  ');

        $event = OrderEvent::where('order_id', $order->id)->sole();
        $this->assertSame(OrderEventType::Comment, $event->type);
        $this->assertSame($manager->id, $event->actor_id);
        $this->assertSame('клієнт подзвонить у пʼятницю', $event->note);
        $this->assertNull($event->from_status);
        $this->assertNull($event->to_status);
        $this->assertNull($event->legacy_id);
        $this->assertEqualsWithDelta(now()->timestamp, $event->occurred_at->timestamp, 5);

        $this->assertSame(OrderStatus::Request, $order->fresh()->status, 'a note does not move the order');

        $body = $this->text($result['html']);
        $this->assertStringContainsString('Коментар', $body);
        $this->assertStringContainsString('Менеджер Запису', $body);
        $this->assertStringContainsString('клієнт подзвонить у пʼятницю', $body);
        $this->assertStringContainsString($event->occurred_at->setTimezone('Europe/Kyiv')->format('d.m.Y H:i'), $body);
    }

    public function test_the_next_note_is_a_new_row_and_the_first_stays(): void
    {
        $order = $this->order();
        $this->actingAs($this->manager());

        $this->press($order, 'перший');
        $this->press($order, 'другий, виправлений');

        $this->assertSame(['перший', 'другий, виправлений'], OrderEvent::where('order_id', $order->id)->orderBy('id')->pluck('note')->all());
    }

    public function test_an_empty_or_blank_text_is_not_stored(): void
    {
        $order = $this->order();
        $this->actingAs($this->manager());

        foreach ([null, '', "   \n\t "] as $text) {
            $this->press($order, $text);
        }

        $this->assertSame(0, $this->eventCount());
    }

    public function test_the_operation_itself_refuses_blank_text_and_text_longer_than_the_column(): void
    {
        $order = $this->order();
        $manager = $this->manager();

        foreach (['', "  \n "] as $blank) {
            try {
                (new LeaveOrderNote)($order, $manager, $blank);
                $this->fail('blank text was accepted');
            } catch (InvalidArgumentException) {
            }
        }
        try {
            (new LeaveOrderNote)($order, $manager, str_repeat('я', LeaveOrderNote::MAX_LENGTH + 1));
            $this->fail('over-long text was accepted');
        } catch (InvalidArgumentException) {
        }

        (new LeaveOrderNote)($order, $manager, str_repeat('я', LeaveOrderNote::MAX_LENGTH));
        $this->assertSame(1, $this->eventCount());
    }

    public function test_a_note_cannot_be_edited_or_deleted_by_the_model_or_from_the_card(): void
    {
        $order = $this->order();
        $manager = $this->manager();
        $event = (new LeaveOrderNote)($order, $manager, 'не чіпати');

        $event->note = 'підмінено';
        try {
            $event->save();
            $this->fail('a note was edited');
        } catch (LogicException) {
        }
        try {
            $event->delete();
            $this->fail('a note was deleted');
        } catch (LogicException) {
        }
        $this->assertSame('не чіпати', $event->fresh()->note);

        $this->actingAs($manager);
        $html = $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        preg_match('/<table class="fi-orders-table">\s*<thead>\s*<tr><th>Коли<\/th>.*?<\/table>/su', $html, $table);
        $this->assertStringContainsString('не чіпати', $table[0]);
        $this->assertStringNotContainsString('<button', $table[0], 'no control in a journal row');
        $this->assertStringNotContainsString('wire:click', $table[0]);

        foreach (['editNote', 'deleteNote', 'editEvent', 'deleteEvent'] as $name) {
            $page = Livewire::test(ViewOrder::class, ['record' => $order->id]);
            try {
                $found = $page->instance()->getAction($name);
            } catch (ActionNotResolvableException) {
                $found = null;
            }
            $this->assertNull($found, "the card offers an action {$name}");
        }
    }

    public function test_the_imports_own_comments_can_still_be_updated(): void
    {
        $order = $this->order();
        $event = OrderEvent::create(['order_id' => $order->id, 'type' => 'comment', 'occurred_at' => now(), 'note' => 'a', 'legacy_actor_id' => 5, 'legacy_id' => 777]);

        $event->forceFill(['note' => 'b'])->save();

        $this->assertSame('b', $event->fresh()->note);
    }

    public function test_opening_the_card_or_the_list_writes_no_event(): void
    {
        $order = $this->order();
        $other = $this->order();
        $manager = $this->manager();
        OrderEvent::create(['order_id' => $order->id, 'type' => 'comment', 'occurred_at' => now(), 'note' => 'x', 'legacy_actor_id' => 5, 'legacy_id' => 1]);
        OrderEvent::create(['order_id' => $order->id, 'type' => 'create', 'occurred_at' => now()]);
        $this->actingAs($manager);

        $before = $this->eventCount();
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete)\b.*\border_events\b/is', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
        $this->get(OrderResource::getUrl('view', ['record' => $other]))->assertOk();
        $this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk();
        $this->get(OrderResource::getUrl('index'))->assertOk();

        $this->assertSame($before, $this->eventCount());
        $this->assertSame([], $writes, 'no statement writes order_events on a GET');
    }

    public function test_the_journal_says_in_words_what_a_missing_name_means(): void
    {
        $order = $this->order();
        OrderEvent::create(['order_id' => $order->id, 'type' => 'comment', 'occurred_at' => '2024-05-01 10:00:00', 'note' => 'зі старого', 'legacy_actor_id' => 900, 'legacy_id' => 11]);
        OrderEvent::create(['order_id' => $order->id, 'type' => 'create', 'occurred_at' => '2024-05-01 09:00:00', 'legacy_id' => 12, 'to_status' => 'request']);
        $this->actingAs($this->manager());

        $body = $this->body($order);

        $this->assertStringContainsString(OrderCardPresenter::STAFF_ACTOR_NOTE, $body);
        $this->assertStringContainsString(OrderCardPresenter::NO_ACTOR_NOTE, $body);
        $this->assertStringContainsString('легасі в журналі не зберегло', $body);
    }

    public function test_a_journal_with_only_named_actors_has_no_such_sentence(): void
    {
        $order = $this->order();
        $manager = $this->manager();
        (new LeaveOrderNote)($order, $manager, 'мій запис');
        $this->actingAs($manager);

        $body = $this->body($order);

        $this->assertStringNotContainsString(OrderCardPresenter::STAFF_ACTOR_NOTE, $body);
        $this->assertStringNotContainsString(OrderCardPresenter::NO_ACTOR_NOTE, $body);
    }

    public function test_an_imported_order_takes_a_note_too_by_a_real_press_and_the_action(): void
    {
        $order = $this->order(4242);
        $manager = $this->manager();
        $this->actingAs($manager);

        $body = $this->body($order);
        $this->assertStringContainsString(OrderCardPresenter::NOTE_BUTTON, $body);
        $this->assertStringNotContainsString('записати не можна', $body);

        $result = $this->press($order, 'клієнт подзвонить у пʼятницю');
        $event = OrderEvent::where('order_id', $order->id)->sole();
        $this->assertSame($manager->id, $event->actor_id);
        $this->assertNull($event->legacy_id, 'a note of ours never gets a legacy_id');
        $this->assertStringContainsString('клієнт подзвонить у пʼятницю', $this->text($result['html']));

        $second = (new LeaveOrderNote)($order, $manager, 'ще один');
        $this->assertSame($order->id, $second->order_id);
        $this->assertSame(2, $this->eventCount());
    }

    public function test_a_note_does_not_change_which_sentence_the_journal_of_a_one_record_order_gets(): void
    {
        $order = $this->order(4243);
        OrderEvent::create(['order_id' => $order->id, 'type' => 'create', 'occurred_at' => '2024-05-01 09:00:00', 'legacy_id' => 21, 'to_status' => 'request']);
        DB::table('orders')->where('id', $order->id)->update(['status' => 'returned']);
        $this->actingAs($manager = $this->manager());

        $this->assertStringContainsString('у ньому один запис', $this->body($order));
        (new LeaveOrderNote)($order, $manager, 'мій запис');
        $this->assertStringContainsString('у ньому один запис', $this->body($order));
    }

    public function test_our_own_order_has_the_button_on_the_card_and_on_the_list_screen(): void
    {
        $order = $this->order();
        $this->actingAs($this->manager());

        $this->assertStringContainsString(OrderCardPresenter::NOTE_BUTTON, $this->body($order));
        $list = $this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent();
        $this->assertStringContainsString('data-leave-note', $list);
        $this->assertStringContainsString("mountAction('leaveNote')", html_entity_decode($list, ENT_QUOTES));
    }

    public function test_a_user_without_full_access_may_not_leave_a_note(): void
    {
        $order = $this->order();

        $this->assertTrue($this->manager()->can('leaveNote', $order));
        $this->assertFalse(User::factory()->create()->can('leaveNote', $order));
    }

    public function test_the_card_does_not_cost_more_queries_for_a_long_journal(): void
    {
        $manager = $this->manager();
        $short = $this->order();
        $long = $this->order();
        // One event is enough to load the actors; an empty journal skips that query.
        (new LeaveOrderNote)($short, $manager, 'один');
        $rows = [];
        foreach (range(1, 80) as $i) {
            $rows[] = [
                'order_id' => $long->id, 'type' => $i % 3 === 0 ? 'comment' : 'process', 'occurred_at' => now()->subMinutes(100 - $i),
                'actor_id' => $i % 5 === 0 ? $manager->id : null, 'legacy_actor_id' => $i % 5 === 0 ? null : 7, 'note' => "запис {$i}", 'legacy_id' => $i,
            ];
        }
        OrderEvent::insert($rows);
        $this->actingAs($manager);

        $count = function (Order $order): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        // Warm-up renders: the first one loads the panel and the label caches.
        $count($short);
        $count($long);
        $this->assertSame($count($short), $count($long));
    }
}
