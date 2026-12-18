<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\TestCase;

/**
 * docs/tasks/P-84-transition-buttons.md: the card's buttons over the P-83
 * operation. The main path goes over real HTTP: the page is fetched, its
 * Livewire snapshot is posted back to the update endpoint, nothing is
 * `Livewire::test()`.
 *
 * Deviation from the card's text, by P-85 / ADR 0029: an imported order gets
 * the reason instead of buttons.
 */
class OrderTransitionButtonsTest extends TestCase
{
    use AssertsNotificationBody;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    private function order(?int $legacyId = null, OrderStatus $status = OrderStatus::Request): Order
    {
        $client = Client::create(['name' => 'Кнопки Клієнт', 'phone' => '+38 (050) 100-20-30', 'phone_key' => '501002030', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => $status, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
            'legacy_id' => $legacyId,
        ]);
    }

    private function manager(): User
    {
        return User::factory()->fullAccess()->create();
    }

    /** @return array{snapshot: string, html: string} */
    private function page(Order $order, string $suffix): array
    {
        $html = $this->get(OrderResource::getUrl('view', ['record' => $order]).$suffix)->assertOk()->getContent();

        return ['snapshot' => $this->snapshotOf($html, 'ViewOrder'), 'html' => $html];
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

    /** One real POST to Livewire's update endpoint; returns the component's new snapshot and html. */
    private function livewirePost(string $snapshot, array $calls, array $updates = [], int $expect = 200): array
    {
        $response = $this->withHeaders(['X-Livewire' => 'true'])->postJson(
            app('livewire')->getUpdateUri(),
            ['components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => $calls]]],
        );
        $response->assertStatus($expect);
        if ($expect !== 200) {
            return ['snapshot' => $snapshot, 'html' => ''];
        }
        $component = $response->json('components.0');

        return ['snapshot' => $component['snapshot'], 'html' => $component['effects']['html'] ?? ''];
    }

    /** Presses a button over HTTP: mount the action, fill the note, confirm. */
    private function press(Order $order, string $status, ?string $note = null, ?string $snapshot = null, int $expect = 200): array
    {
        $snapshot ??= $this->page($order, '')['snapshot'];
        $mounted = $this->livewirePost($snapshot, [['path' => '', 'method' => 'mountAction', 'params' => ['transition', ['status' => $status], []]]], expect: $expect);

        return $this->livewirePost(
            $mounted['snapshot'],
            [['path' => '', 'method' => 'callMountedAction', 'params' => [[]]]],
            $note === null ? [] : ['mountedActions.0.data.note' => $note],
            $expect,
        );
    }

    private function text(string $html): string
    {
        return preg_replace('/\s+/u', ' ', trim(strip_tags(html_entity_decode($html, ENT_QUOTES))));
    }

    /** @return list<string> */
    private function buttonLabels(string $html): array
    {
        preg_match_all('/<button[^>]*fi-orders-transition__button[^>]*>(.*?)<\/button>/su', $html, $m);

        return array_map(fn ($label) => $this->text($label), $m[1]);
    }

    private function currentStatusLabel(string $html): string
    {
        preg_match('/data-order-heading-status[^>]*>(.*?)<\/span>/su', $html, $m);

        return $this->text($m[1]);
    }

    /** The journal rows of the "Події" table as plain text, newest last. @return list<string> */
    private function journalRows(string $html): array
    {
        preg_match('/<table class="fi-orders-table">\s*<thead>\s*<tr><th>Коли<\/th>.*?<tbody>(.*?)<\/tbody>/su', $html, $m);
        preg_match_all('/<tr>(.*?)<\/tr>/su', $m[1] ?? '', $rows);

        return array_map(fn ($row) => $this->text(str_replace('</td>', ' | ', $row)), $rows[1]);
    }

    public function test_a_transition_goes_through_over_http_with_the_actor_and_the_note(): void
    {
        $order = $this->order();
        $manager = $this->manager();
        $this->actingAs($manager);

        $result = $this->press($order, 'issued', 'клієнт забрав сам');

        $this->assertSame(OrderStatus::Issued, $order->fresh()->status);
        $event = OrderEvent::where('order_id', $order->id)->sole();
        $this->assertSame(OrderEventType::Transition, $event->type);
        $this->assertSame($manager->id, $event->actor_id);
        $this->assertSame(OrderStatus::Request, $event->from_status);
        $this->assertSame(OrderStatus::Issued, $event->to_status);
        $this->assertSame('клієнт забрав сам', $event->note);
        $this->assertEqualsWithDelta(now()->timestamp, $event->occurred_at->timestamp, 5);
        $this->assertNotNull($result['html']);
    }

    public function test_the_journal_shows_the_new_row_in_the_same_response_without_a_reload(): void
    {
        $order = $this->order();
        $manager = $this->manager();
        $this->actingAs($manager);

        $before = $this->page($order, '');
        $this->assertSame([], $this->journalRows($before['html']));

        $result = $this->press($order, 'processing', 'взяв я', snapshot: $before['snapshot']);

        $rows = $this->journalRows($result['html']);
        $this->assertCount(1, $rows);
        $this->assertStringContainsString($this->currentStatusLabel($result['html']), $rows[0]);
        $this->assertStringContainsString($manager->name, $rows[0]);
        $this->assertStringContainsString('взяв я', $rows[0]);
        $this->assertStringContainsString($this->currentStatusLabel($result['html']), $this->text($result['html']));
        $this->assertNotSame($this->currentStatusLabel($before['html']), $this->currentStatusLabel($result['html']));
    }

    public function test_the_list_screen_card_shows_the_row_at_once_too(): void
    {
        $order = $this->order();
        $this->actingAs($this->manager());

        $html = $this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent();
        $result = $this->press($order, 'paid', snapshot: $this->snapshotOf($html, 'ListOrders'));

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
        $this->assertCount(1, $this->journalRows($result['html']));
    }

    public function test_every_status_but_the_current_has_a_button_and_none_is_greyed_out(): void
    {
        $this->actingAs($this->manager());

        foreach (OrderStatus::cases() as $current) {
            $html = $this->page($this->order(null, $current), '')['html'];

            $this->assertCount(count(OrderStatus::cases()) - 1, $this->buttonLabels($html), $current->value);
            $this->assertNotContains($this->currentStatusLabel($html), $this->buttonLabels($html), 'no button leads to the status the order has');
            $this->assertStringNotContainsString('disabled', implode('', array_map(fn ($l) => $l, $this->buttonLabels($html))));
            $this->assertDoesNotMatchRegularExpression('/fi-orders-transition__button[^>]*disabled/', $html);
        }
    }

    public function test_button_labels_and_journal_labels_are_the_same_words(): void
    {
        $manager = $this->manager();
        $this->actingAs($manager);

        $seen = [];
        foreach (OrderStatus::cases() as $target) {
            $order = $this->order(null, $target === OrderStatus::Request ? OrderStatus::Processing : OrderStatus::Request);
            $page = $this->page($order, '');
            $from = $this->currentStatusLabel($page['html']);
            $labels = $this->buttonLabels($page['html']);

            $targetLabel = $labels[array_search($target, array_values(array_filter(OrderStatus::cases(), fn ($s) => $s !== $order->status)), true)];
            $result = $this->press($order, $target->value, snapshot: $page['snapshot']);

            $rows = $this->journalRows($result['html']);
            $this->assertStringContainsString("{$from} → {$targetLabel} |", $rows[0], "journal and button disagree for {$target->value}");
            $this->assertSame($targetLabel, $this->currentStatusLabel($result['html']));
            $seen[] = $targetLabel;
        }

        $this->assertCount(7, array_unique($seen));
        foreach ($seen as $label) {
            $this->assertMatchesRegularExpression('/[а-яіїєґ]/iu', $label, 'Ukrainian, not an enum code');
        }
    }

    public function test_one_transition_adds_exactly_one_event(): void
    {
        $order = $this->order();
        $this->actingAs($this->manager());

        $this->press($order, 'processing');
        $this->assertSame(1, OrderEvent::where('order_id', $order->id)->count());

        $this->press($order, 'verbal');
        $this->assertSame(2, OrderEvent::where('order_id', $order->id)->count());
    }

    public function test_no_note_leaves_the_note_empty_and_a_same_status_press_writes_nothing(): void
    {
        $order = $this->order();
        $this->actingAs($this->manager());

        $this->press($order, 'processing');
        $this->assertNull(OrderEvent::where('order_id', $order->id)->sole()->note);

        $this->press($order, 'processing');
        $this->assertSame(1, OrderEvent::where('order_id', $order->id)->count());
    }

    public function test_the_role_decides_in_both_directions(): void
    {
        $order = $this->order();

        $this->actingAs($this->manager());
        $page = $this->page($order, '');
        $this->assertNotEmpty($this->buttonLabels($page['html']), 'full access sees the buttons');

        $this->actingAs(User::factory()->staff()->create());
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertForbidden();

        $this->press($order, 'issued', snapshot: $page['snapshot'], expect: 403);

        $this->assertSame(OrderStatus::Request, $order->fresh()->status);
        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->count());

        $this->actingAs($this->manager());
        $this->press($order, 'issued', snapshot: $page['snapshot']);
        $this->assertSame(OrderStatus::Issued, $order->fresh()->status);
    }

    public function test_the_policy_says_the_same_as_the_screen(): void
    {
        $order = $this->order();

        $this->assertTrue($this->manager()->can('transition', $order));
        $this->assertFalse(User::factory()->staff()->create()->can('transition', $order));
    }

    public function test_an_imported_order_has_the_reason_instead_of_buttons(): void
    {
        $order = $this->order(4711, OrderStatus::Returned);
        $this->actingAs($this->manager());

        $html = $this->page($order, '')['html'];
        $text = $this->text($html);

        $this->assertSame([], $this->buttonLabels($html));
        $this->assertStringNotContainsString('mountAction(&#039;transition&#039;', $html);
        $this->assertStringNotContainsString("mountAction('transition'", $html);
        $this->assertStringContainsString($this->text(ImportedOrderIsReadOnly::make()->getMessage()), $text);
        $this->assertStringContainsString('до перемикання', $text);
        $this->assertStringContainsString('у старій адмінці', $text);
        $this->assertStringContainsString('наступний імпорт', $text);

        $this->assertStringContainsString('fi-orders-transition-refusal', $this->get(OrderResource::getUrl('index').'?order='.$order->id)->getContent());
    }

    public function test_a_forged_press_on_an_imported_order_meets_the_operation(): void
    {
        $order = $this->order(4712, OrderStatus::Returned);
        $this->actingAs($this->manager());

        $this->press($order, 'processing');

        $this->assertSame('returned', DB::table('orders')->where('id', $order->id)->value('status'));
        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->count());

        $this->expectException(ImportedOrderIsReadOnly::class);
        (new TransitionOrder)($order, OrderStatus::Processing, $this->manager(), 'forged, no screen');
    }

    public function test_the_livewire_action_refuses_an_imported_order_with_the_words_of_the_exception(): void
    {
        $order = $this->order(4713, OrderStatus::Returned);
        $this->actingAs($this->manager());

        Livewire::test(ListOrders::class, ['orderId' => $order->id])
            ->callAction('transition', ['note' => null], ['status' => 'processing'])
            ->assertNotified();

        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->count());
    }

    public function test_a_status_outside_the_ladder_is_refused_quietly(): void
    {
        $order = $this->order();
        $this->actingAs($this->manager());

        $this->press($order, 'cancelled');

        $this->assertSame(OrderStatus::Request, $order->fresh()->status);
        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->count());
    }

    public function test_the_card_class_is_still_the_view_page(): void
    {
        $this->assertTrue(method_exists(ViewOrder::class, 'transitionAction'));
        $this->assertTrue(method_exists(ListOrders::class, 'transitionAction'));
    }

    /** P-211: the notification of the refusal carries the exception's words, not only its title. */
    public function test_the_livewire_refusal_shows_the_person_why_the_status_is_not_changed_here(): void
    {
        $order = $this->order(4714, OrderStatus::Returned);
        $this->actingAs($this->manager());

        Livewire::test(ListOrders::class, ['orderId' => $order->id])
            ->callAction('transition', ['note' => null], ['status' => 'processing']);

        $this->assertNotificationBody(
            'Статус перенесеного замовлення не змінюється',
            'Статус перенесеного замовлення тут змінити не можна',
            'до перемикання лишається системою обліку',
            'у старій адмінці (Webasyst) прокату',
        );
    }
}
