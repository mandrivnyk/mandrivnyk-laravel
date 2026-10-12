<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\LeaveOrderNote;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-251-the-note-opens-in-a-modal.md: the note is written in a field that unfolds under the button,
 * not in a modal. The rules of P-220 are OrderNoteTest's and stay as they were. What is pinned here is the
 * way of entry: unfolding, typing and cancelling are the browser's alone and write nothing (P-194); only the
 * press on "Записати" reaches the server, and the server asks the policy again. That the field really
 * opens under the button, in a browser, is the owner's look; here the markup it follows from is read.
 */
class OrderNoteFieldTest extends TestCase
{
    use RefreshDatabase;

    private function order(): Order
    {
        $client = Client::create(['name' => 'Поле Клієнт', 'phone' => '+38 (050) 100-20-31', 'phone_key' => '501002031', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    private function viewUrl(Order $order): string
    {
        return OrderResource::getUrl('view', ['record' => $order]);
    }

    private function snapshotOf(string $html): string
    {
        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m);
        foreach ($m[1] as $raw) {
            $snapshot = html_entity_decode($raw, ENT_QUOTES);
            if (str_ends_with(json_decode($snapshot, true)['memo']['name'], 'ViewOrder')) {
                return $snapshot;
            }
        }
        $this->fail('no Livewire snapshot of ViewOrder on the page');
    }

    private function lwPost(string $snapshot, array $calls): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['X-Livewire' => 'true'])->postJson(
            app('livewire')->getUpdateUri(),
            ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => $calls]]],
        );
    }

    private function save(string $snapshot, string $text): \Illuminate\Testing\TestResponse
    {
        return $this->lwPost($snapshot, [['path' => '', 'method' => 'mountAction', 'params' => ['leaveNote', ['text' => $text], []]]]);
    }

    /** @return array{0: DOMXPath, 1: \DOMNode} the page and the wrapper of the note */
    private function note(string $url): array
    {
        $xp = $this->xpath($this->get($url)->assertOk()->getContent());
        $wrap = $xp->query('//*[contains(@class,"adm-ord-journal-note")][@x-data]');
        $this->assertSame(1, $wrap->length);

        return [$xp, $wrap->item(0)];
    }

    public function test_the_button_unfolds_a_field_under_itself_and_there_is_no_modal(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());

        foreach ([$this->viewUrl($order), OrderResource::getUrl('index').'?order='.$order->id] as $url) {
            [$xp, $wrap] = $this->note($url);

            $this->assertSame('{ open: false, text: \'\' }', $wrap->getAttribute('x-data'), 'folded by default: '.$url);
            $button = $xp->query('./button[@data-leave-note]', $wrap);
            $this->assertSame(1, $button->length);
            $this->assertSame('Лишити запис', trim($button->item(0)->textContent), 'the words of the button did not change (P-211)');
            $this->assertStringContainsString('open = true', $button->item(0)->getAttribute('x-on:click'));
            $this->assertSame(1, $xp->query('./button[@data-leave-note]/following-sibling::*[@data-note-field][@x-show="open"][@x-cloak]', $wrap)->length, 'the field is right under the button, folded before Alpine has started too');
            $this->assertSame(1, $xp->query('./*[@data-note-field]//textarea', $wrap)->length);
            $this->assertSame(1, $xp->query('./*[@data-note-field]//button[@data-note-save]', $wrap)->length, 'save');
            $this->assertSame(1, $xp->query('./*[@data-note-field]//button[@data-note-cancel]', $wrap)->length, 'cancel');

            $html = html_entity_decode($this->get($url)->getContent(), ENT_QUOTES);
            $this->assertStringNotContainsString("mountAction('leaveNote')", $html, 'no press that opens a modal');
        }
    }

    public function test_the_action_has_no_modal_the_press_runs_it_at_once(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());

        $page = Livewire::test(ViewOrder::class, ['record' => $order->id])->call('mountAction', 'leaveNote', ['text' => 'без вікна'], []);

        $this->assertSame([], $page->get('mountedActions'), 'nothing is left mounted: there was no modal to leave');
        $this->assertSame('без вікна', OrderEvent::where('order_id', $order->id)->sole()->note);
    }

    /** P-194: opening the card, unfolding the field and typing in it write nothing. Over HTTP, statement by statement. */
    public function test_unfolding_and_typing_write_no_event(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete)\b.*\border_events\b/is', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        [$xp, $wrap] = $this->note($this->viewUrl($order));
        $this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk();

        // Unfolding is Alpine's: neither the button nor the field's text is wired to the server.
        $button = $xp->query('./button[@data-leave-note]', $wrap)->item(0);
        $this->assertFalse($button->hasAttribute('wire:click'));
        $this->assertStringNotContainsString('$wire', $button->getAttribute('x-on:click'));
        $field = $xp->query('.//textarea', $wrap)->item(0);
        foreach (['wire:model', 'wire:model.live', 'wire:model.blur', 'wire:change', 'wire:input', 'wire:keydown'] as $wired) {
            $this->assertFalse($field->hasAttribute($wired), "typing is not sent to the server: {$wired}");
        }
        $this->assertSame('text', $field->getAttribute('x-model'));
        $fieldHtml = $wrap->ownerDocument->saveHTML($xp->query('./*[@data-note-field]', $wrap)->item(0));
        $this->assertStringNotContainsString('wire:', $fieldHtml, 'nothing in the unfolded field is wired to Livewire');
        $this->assertSame(1, substr_count($fieldHtml, '$wire.'), 'one call to the server in the whole field: "Записати"');

        // A round trip to the page that does not press "Записати" (the card refreshes) writes nothing either.
        $html = $this->get($this->viewUrl($order))->getContent();
        $this->lwPost($this->snapshotOf($html), [['path' => '', 'method' => '$refresh', 'params' => []]])->assertOk();
        Livewire::test(ViewOrder::class, ['record' => $order->id])->call('$refresh');

        $this->assertSame(0, OrderEvent::count(), 'the journal is empty: no draft, no event');
        $this->assertSame([], $writes, 'no statement writes order_events until "Записати"');
    }

    public function test_cancel_is_the_browsers_alone_and_the_server_has_no_cancel(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());

        [$xp, $wrap] = $this->note($this->viewUrl($order));
        $cancel = $xp->query('.//button[@data-note-cancel]', $wrap)->item(0);

        $this->assertSame("open = false; text = ''", $cancel->getAttribute('x-on:click'), 'folds the field and empties the text');
        $this->assertSame('Скасувати', trim($cancel->textContent));
        $this->assertFalse($cancel->hasAttribute('wire:click'));
        $this->assertStringNotContainsString('$wire', $cancel->getAttribute('x-on:click'), 'cancel does not call the server at all');
        $this->assertSame(0, OrderEvent::count());
    }

    public function test_save_sends_the_text_and_is_the_only_thing_that_does(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create(['name' => 'Автор Запису']);
        $this->actingAs($user);

        [$xp, $wrap] = $this->note($this->viewUrl($order));
        $save = $xp->query('.//button[@data-note-save]', $wrap)->item(0);
        $this->assertSame("\$wire.mountAction('leaveNote', { text: text })", $save->getAttribute('x-on:click'));
        $this->assertSame('text.trim() === \'\'', $save->getAttribute('x-bind:disabled'), 'an empty field does not offer to save');
        $this->assertTrue($save->hasAttribute('disabled'), 'and it is disabled before Alpine has started');
        $this->assertSame(1, substr_count(html_entity_decode($this->get($this->viewUrl($order))->getContent(), ENT_QUOTES), "mountAction('leaveNote'"), 'the only call of the action on the page');

        $html = $this->get($this->viewUrl($order))->getContent();
        $response = $this->save($this->snapshotOf($html), '  звернувся по телефону  ')->assertOk();

        $event = OrderEvent::where('order_id', $order->id)->sole();
        $this->assertSame('звернувся по телефону', $event->note);
        $this->assertSame($user->id, $event->actor_id);
        $this->assertContains('order-note-saved', array_column($response->json('components.0.effects.dispatches') ?? [], 'name'), 'the browser is told to fold the field');
        $this->assertStringContainsString('звернувся по телефону', $response->json('components.0.effects.html'), 'and the new note is in the journal at once');
    }

    public function test_a_blank_or_too_long_text_is_refused_by_the_server_whatever_the_browser_did(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());
        $snapshot = $this->snapshotOf($this->get($this->viewUrl($order))->getContent());

        foreach (['', "  \n\t ", str_repeat('я', LeaveOrderNote::MAX_LENGTH + 1)] as $text) {
            $response = $this->save($snapshot, $text)->assertOk();
            $this->assertNotContains('order-note-saved', array_column($response->json('components.0.effects.dispatches') ?? [], 'name'), 'a refusal does not fold the field');
        }

        $this->assertSame(0, OrderEvent::count());
    }

    public function test_the_server_asks_the_policy_again_when_the_note_is_saved(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());

        $html = $this->get($this->viewUrl($order))->assertOk()->getContent();
        $this->assertStringContainsString('data-note-field', $html, 'the control control: this user is offered the field');
        $snapshot = $this->snapshotOf($html);

        // The right goes away while the page is open: the button was already drawn.
        Gate::before(fn (User $user, string $asked): ?bool => $asked === 'leaveNote' ? false : null);

        $this->save($snapshot, 'тепер без права')->assertForbidden();
        $this->assertSame(0, OrderEvent::count(), 'nothing is written for a user without the right');
        $this->assertStringNotContainsString('data-note-field', $this->get($this->viewUrl($order))->getContent(), 'and the page no longer offers the field');
    }

    public function test_the_field_does_not_follow_the_reader_from_one_order_to_another(): void
    {
        $first = $this->order();
        $second = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());

        $keys = [];
        foreach ([$first, $second] as $order) {
            foreach ([$this->viewUrl($order), OrderResource::getUrl('index').'?order='.$order->id] as $url) {
                [, $wrap] = $this->note($url);
                $this->assertSame('{ open: false, text: \'\' }', $wrap->getAttribute('x-data'), 'every order opens folded and empty: '.$url);
                $this->assertSame('order-note-'.$order->id, $wrap->getAttribute('wire:key'), 'the element is keyed by its order, so a new order is a new element for the morph');
                $keys[$url] = $wrap->getAttribute('wire:key');
            }
        }
        $this->assertCount(2, array_unique($keys), 'one key per order, the same on both screens');
    }
}
