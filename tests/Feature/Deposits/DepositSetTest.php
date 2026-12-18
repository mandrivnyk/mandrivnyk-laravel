<?php

namespace Tests\Feature\Deposits;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Actions\ReturnDeposit;
use App\Modules\Rental\Actions\ReturnWholeDeposit;
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Actions\TakeOrderDeposit;
use App\Modules\Rental\Actions\WithholdDeposit;
use App\Modules\Rental\Deposit\DepositSets;
use App\Modules\Rental\Deposit\DepositTaking;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Filament\Resources\Deposits\DepositResource;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\Models\FleetUnit;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\Concerns\MakesDepositFixtures;
use Tests\TestCase;

/**
 * P-270: money and a document are taken with one choice, once per order, and come back whole or by part;
 * the title of the block tells what is on hand now. Texts are pinned on the BODY (P-211), the main path
 * goes over real HTTP.
 */
class DepositSetTest extends TestCase
{
    use AssertsNotificationBody;
    use MakesDepositFixtures;
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
        $this->depositLocation();
        $this->manager = User::factory()->fullAccess()->create();
    }

    private function order(int $price = 3800): Order
    {
        static $n = 0;
        $n++;
        $client = Client::create(['name' => "Клієнт {$n}", 'phone' => sprintf('+38 (067) 123-%04d', $n), 'phone_key' => sprintf('67123%04d', $n), 'source_site' => 'prokat']);
        $line = ['product_id' => $this->depositProduct("set{$n}", ['used' => $price])->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1];

        return $this->markIssued((new CreateOrder)($this->manager, $client->id, null, [$line])->order->fresh());
    }

    private function url(Order $order): string
    {
        return OrderResource::getUrl('view', ['record' => $order]);
    }

    private function page(Order $order): string
    {
        $this->actingAs($this->manager);

        return $this->get($this->url($order))->assertOk()->getContent();
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    private function squash(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES)));
    }

    /** The title line of the deposit block as the person reads it, and its state mark. */
    private function heading(Order $order): array
    {
        $xp = $this->xpath($this->page($order));
        $fact = $xp->query('//*[@data-card-block="deposit"]//*[@data-order-deposits-taken]');
        $this->assertSame(1, $fact->length);

        return [$this->squash($fact->item(0)->textContent), $fact->item(0)->getAttribute('data-deposit-state')];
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

        return ['snapshot' => $component['snapshot'], 'html' => $component['effects']['html'] ?? ''];
    }

    private function bundle(Order $order, DepositTaking $taking = DepositTaking::CashAndDocument, float $amount = 1900, string $document = 'Водійські права'): array
    {
        return (new TakeOrderDeposit)($order, $taking, $this->manager, $amount, $document);
    }

    private function unit(): FleetUnit
    {
        $product = $this->depositProduct('set-unit', ['used' => 100], ['tracks_units' => true]);

        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => 'SET-1', 'size' => 'M',
            'current_location_id' => $this->depositLocation()->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => now()->toDateString(),
        ]);
    }

    public function test_the_choice_has_four_variants_and_no_document_alone(): void
    {
        $this->assertSame(['cash', 'transfer', 'cash_document', 'transfer_document'], array_keys(DepositTaking::options()));
        $this->assertNotContains('document', array_keys(DepositTaking::options()));

        $order = $this->order();
        $this->actingAs($this->manager);
        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->callAction('takeDeposit', ['kind' => 'document', 'amount' => null, 'document_kind' => 'Паспорт'])
            ->assertHasActionErrors(['kind']);
        $this->assertSame(0, Deposit::count(), 'a document alone is not a choice');
    }

    public function test_the_sum_proposed_follows_the_choice_and_comes_from_the_rule_before_any_document_is_written(): void
    {
        $order = $this->order(3800);
        $this->assertSame(0, Deposit::count(), 'no document row exists yet: the sum with a document is said, not read from rows');
        $this->actingAs($this->manager);
        $page = $this->get($this->url($order))->assertOk()->getContent();
        $mounted = $this->lw($this->snapshotOf($page, 'ViewOrder'), [['path' => '', 'method' => 'mountAction', 'params' => ['takeDeposit', [], []]]]);

        $this->assertStringContainsString('"amount":3800', $mounted['snapshot'], 'the full sum offered first');
        $withDoc = $this->lw($mounted['snapshot'], [], ['mountedActions.0.data.kind' => 'cash_document']);
        $this->assertStringContainsString('"amount":1900', $withDoc['snapshot'], 'with a document: the share the order own percent leaves');
        $back = $this->lw($withDoc['snapshot'], [], ['mountedActions.0.data.kind' => 'transfer']);
        $this->assertStringContainsString('"amount":3800', $back['snapshot']);
    }

    public function test_money_plus_a_document_is_taken_over_http_as_one_taking_of_two_rows(): void
    {
        $order = $this->order(3800);
        $this->actingAs($this->manager);
        $page = $this->get($this->url($order))->assertOk()->getContent();
        $mounted = $this->lw($this->snapshotOf($page, 'ViewOrder'), [['path' => '', 'method' => 'mountAction', 'params' => ['takeDeposit', [], []]]]);
        $chosen = $this->lw($mounted['snapshot'], [], ['mountedActions.0.data.kind' => 'cash_document']);
        $done = $this->lw($chosen['snapshot'], [['path' => '', 'method' => 'callMountedAction', 'params' => [[]]]], [
            'mountedActions.0.data.amount' => '1850',
            'mountedActions.0.data.document_kind' => 'Водійські права',
        ]);

        [$document, $money] = [Deposit::where('kind', 'document')->sole(), Deposit::where('kind', 'cash')->sole()];
        $this->assertSame(2, Deposit::count());
        $this->assertSame('1850.00', $money->held_amount, 'the sum is the person own: the rule only proposed 1900');
        $this->assertSame('1900.00', $money->expected_amount, 'what the order expected WITH a document');
        $this->assertSame('Водійські права', $document->document_kind);
        $this->assertTrue($money->held_at->equalTo($document->held_at));
        $this->assertSame($money->held_by, $document->held_by);
        $text = $this->squash($done['html']);
        $this->assertStringContainsString('Готівка 1 850 грн', $text);
        $this->assertStringContainsString('Документ: Водійські права', $text);
        $this->assertSame(2, substr_count($done['html'], 'data-deposit-partner'), 'both rows say they are one deposit');
        $this->assertStringContainsString('одна застава: гроші й документ, узяті разом (Документ: Водійські права)', $text);
        $this->assertStringContainsString('одна застава: гроші й документ, узяті разом (Готівка 1 850 грн)', $text);
        $this->assertSame(2, OrderEvent::where('type', OrderEventType::DepositHeld->value)->count());
    }

    public function test_a_taking_without_the_kind_of_the_document_writes_nothing(): void
    {
        $order = $this->order();

        foreach ([null, '   '] as $kind) {
            try {
                (new TakeOrderDeposit)($order, DepositTaking::TransferAndDocument, $this->manager, 1900, $kind);
                $this->fail('refused');
            } catch (DepositRefused $e) {
                $this->assertSame(DepositRefused::documentKindMissing()->getMessage(), $e->getMessage());
            }
        }
        $this->assertSame(0, Deposit::count(), 'the money row went back with the refused document: a taking is whole or nothing');

        foreach ([null, 0.0] as $amount) {
            try {
                (new TakeOrderDeposit)($order, DepositTaking::CashAndDocument, $this->manager, $amount, 'Паспорт');
                $this->fail('refused');
            } catch (DepositRefused $e) {
                $this->assertSame(DepositRefused::amountMissing()->getMessage(), $e->getMessage());
            }
        }
        $this->assertSame(0, Deposit::count());
    }

    public function test_the_second_taking_on_an_order_is_refused_and_the_refusal_names_what_is_there(): void
    {
        $order = $this->order(3700);
        $this->actingAs($this->manager);
        (new TakeOrderDeposit)($order, DepositTaking::Cash, $this->manager, 3700);

        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->callAction('takeDeposit', ['kind' => 'cash_document', 'amount' => 1850, 'document_kind' => 'Паспорт']);

        $this->assertNotificationBody('Заставу не взято', 'За цим замовленням уже взято: Готівка 3 700 грн', 'на руках', 'Другий раз заставу на те саме замовлення не беруть');
        $this->assertSame(1, Deposit::count(), 'nothing was written by the refused taking');
        $this->assertSame(1, OrderEvent::where('type', OrderEventType::DepositHeld->value)->count());
    }

    /**
     * P-683: the list in `:what` was Ukrainian whatever the panel said. The message stays Ukrainian (the log reads it);
     * the screen words the whole sentence, the list included, in the language of the panel. The amount is data: its ` грн` suffix comes from MoneyLabel::whole(), shared with the storefront account and the
     * stored notes, and is left as it is (named in P-683).
     */
    public function test_the_list_of_deposits_in_the_refusal_is_in_the_language_of_the_panel(): void
    {
        $order = $this->order(3700);
        $this->actingAs($this->manager);
        [$money] = $this->bundle($order, DepositTaking::CashAndDocument, 1850);
        (new ReturnDeposit)($money, $this->manager);

        try {
            $this->bundle($order);
            $this->fail('refused');
        } catch (DepositRefused $e) {
            $this->assertStringContainsString('Готівка 1 850 грн (повернуто), Документ: ', $e->getMessage());
            foreach (['de' => ['Bargeld 1 850', 'zurückgegeben'], 'en' => ['Cash 1 850', 'returned']] as $locale => $words) {
                app()->setLocale($locale);
                $said = $e->translated();
                $this->assertDoesNotMatchRegularExpression('/[\x{0400}-\x{04FF}]/u', str_replace(['Водійські права', ' грн'], '', $said), "{$locale}: {$said}");
                foreach ($words as $word) {
                    $this->assertStringContainsString($word, $said, $locale);
                }
            }
        }
    }

    public function test_the_refusal_counts_a_closed_deposit_too_and_says_so(): void
    {
        $order = $this->order(3700);
        [$money, $document] = $this->bundle($order, DepositTaking::CashAndDocument, 1850);
        (new ReturnDeposit)($money, $this->manager);

        try {
            $this->bundle($order);
            $this->fail('refused');
        } catch (DepositRefused $e) {
            $this->assertStringContainsString('За цим замовленням уже взято: Готівка 1 850 грн (повернуто)', $e->getMessage());
        }
        $this->assertNotNull($document);
    }

    public function test_return_all_returns_every_part_on_hand_in_one_press(): void
    {
        $order = $this->order();
        $this->bundle($order);
        $this->actingAs($this->manager);

        $page = $this->get($this->url($order))->assertOk()->getContent();
        $this->assertSame(1, substr_count($page, 'data-deposit-return-all'), 'the button of the whole deposit stands once');
        $this->assertStringContainsString('Готівка 1 900 грн, Документ: Водійські права', $this->squash(Livewire::test(ViewOrder::class, ['record' => $order->id])->mountAction('returnAllDeposits')->html()), 'the confirmation names what goes back');
        $mounted = $this->lw($this->snapshotOf($page, 'ViewOrder'), [['path' => '', 'method' => 'mountAction', 'params' => ['returnAllDeposits', [], []]]]);
        $done = $this->lw($mounted['snapshot'], [['path' => '', 'method' => 'callMountedAction', 'params' => [[]]]]);

        $this->assertSame([DepositStatus::Returned, DepositStatus::Returned], Deposit::orderBy('id')->get()->map->status->all());
        $this->assertSame('1900.00', Deposit::where('kind', 'cash')->sole()->returned_amount);
        $this->assertSame(2, OrderEvent::where('type', OrderEventType::DepositReturned->value)->count(), 'each part has its own event with the actor');
        $this->assertStringNotContainsString('data-deposit-return-all', $done['html']);
        $this->assertSame(['Заставу закрито: усе повернуто, на руках нічого немає.', 'closed'], $this->heading($order));
    }

    public function test_return_all_leaves_a_closed_part_as_it_was_and_refuses_when_nothing_is_on_hand(): void
    {
        $order = $this->order();
        [$money, $document] = $this->bundle($order);
        (new ReturnDeposit)($document, $this->manager);
        $closedAt = $document->fresh()->returned_at;
        $this->travel(5)->minutes();

        $component = Livewire::actingAs($this->manager)->test(ViewOrder::class, ['record' => $order->id]);
        $component->callAction('returnAllDeposits');
        $this->assertSame(DepositStatus::Returned, $money->fresh()->status);
        $this->assertTrue($closedAt->equalTo($document->fresh()->returned_at), 'the part already closed is not touched');

        $component->callAction('returnAllDeposits');
        $this->assertNotificationBody('Заставу не повернуто', 'На руках за цим замовленням нічого немає');
    }

    public function test_return_all_is_all_or_nothing(): void
    {
        $order = $this->order();
        [$money, $document] = $this->bundle($order);
        $order->update(['legacy_id' => 777]);

        try {
            (new ReturnWholeDeposit)($order, $this->manager);
            $this->fail('refused');
        } catch (DepositRefused $e) {
            $this->assertSame(DepositRefused::importedOrder()->getMessage(), $e->getMessage());
        }
        $this->assertSame([DepositStatus::Held, DepositStatus::Held], [$money->fresh()->status, $document->fresh()->status]);
    }

    public function test_returning_only_the_document_leaves_the_money_on_hand_and_the_title_says_so(): void
    {
        $order = $this->order();
        [$money, $document] = $this->bundle($order);
        $this->actingAs($this->manager);

        $page = $this->get($this->url($order))->assertOk()->getContent();
        $mounted = $this->lw($this->snapshotOf($page, 'ViewOrder'), [['path' => '', 'method' => 'mountAction', 'params' => ['returnDeposit', ['deposit' => $document->id], []]]]);
        $done = $this->lw($mounted['snapshot'], [['path' => '', 'method' => 'callMountedAction', 'params' => [[]]]]);

        $this->assertSame(DepositStatus::Held, $money->fresh()->status, 'the money stays with us');
        $this->assertSame(DepositStatus::Returned, $document->fresh()->status);
        [$line, $state] = $this->heading($order);
        $this->assertSame('Що лишив клієнт: Готівка 1 900 грн (документ уже повернуто)', $line);
        $this->assertSame('held', $state);
        $this->assertStringNotContainsString('data-deposit-return-all', $done['html'], 'one part on hand: the row own button is the whole return');
    }

    public function test_partial_return_and_withholding_of_the_money_part_work_as_before(): void
    {
        $order = $this->order();
        [$money, $document] = $this->bundle($order);
        $unit = $this->unit();
        $this->actingAs($this->manager);

        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->callAction('withholdDeposit', ['returned_amount' => 1500, 'reason' => 'пошкоджено', 'unit_id' => $unit->id], ['deposit' => $money->id]);

        $money = $money->fresh();
        $this->assertSame(DepositStatus::PartiallyReturned, $money->status);
        $this->assertSame('400.00', $money->withheld_amount);
        $this->assertSame(DepositStatus::Held, $document->fresh()->status, 'the document waits until the person decides');
        $this->assertSame('document', $this->heading($order)[1], 'the money is closed: only the document is with us');
    }

    public function test_the_title_in_all_four_states(): void
    {
        $order = $this->order(3800);

        $this->assertSame(['Що лишив клієнт: Заставу ще не взято.', 'none'], $this->heading($order));

        [$money, $document] = $this->bundle($order);
        $this->assertSame(['Що лишив клієнт: Готівка 1 900 грн, Документ: Водійські права', 'held'], $this->heading($order));

        (new ReturnDeposit)($money, $this->manager);
        $this->assertSame(['На руках лишився лише документ: Водійські права. Грошей на руках немає.', 'document'], $this->heading($order));

        (new ReturnDeposit)($document, $this->manager);
        $this->assertSame(['Заставу закрито: усе повернуто, на руках нічого немає.', 'closed'], $this->heading($order));
    }

    public function test_a_title_of_a_deposit_kept_in_part_says_so_and_lists_nothing(): void
    {
        $order = $this->order(3800);
        [$money, $document] = $this->bundle($order, DepositTaking::CashAndDocument, 1000);
        (new WithholdDeposit)($money, $this->manager, 800, 'пошкоджено', $this->unit());
        (new ReturnDeposit)($document, $this->manager);

        $this->assertSame(['Заставу закрито: частину утримано, на руках нічого немає.', 'closed'], $this->heading($order));
    }

    /**
     * The state of order 1712 on 2026-10-13 and of 1713: old rows that no form can write now. The screen opens and reads them.
     */
    public function test_the_old_states_still_open_and_read_honestly(): void
    {
        $closed = $this->order(3700);
        $t1 = now()->subDays(2);
        $t2 = now()->subHour();
        $first = (new TakeDeposit)($closed, DepositKind::Cash, $this->manager, 3700, null, $t1);
        $second = (new TakeDeposit)($closed, DepositKind::Cash, $this->manager, 3700, null, $t2);
        $document = (new TakeDeposit)($closed, DepositKind::Document, $this->manager, null, 'Водійські права', $t2);
        foreach ([$first, $second, $document] as $row) {
            (new ReturnDeposit)($row, $this->manager);
        }

        [$line, $state] = $this->heading($closed);
        $this->assertSame('Заставу закрито: усе повернуто, на руках нічого немає.', $line);
        $this->assertSame('closed', $state);
        $this->assertStringNotContainsString('Що лишив клієнт', $line);

        $xp = $this->xpath($this->page($closed));
        $rows = $xp->query('//*[@data-card-block="deposit"]//tr[@data-deposit-row]');
        $this->assertSame(3, $rows->length, 'no returned row is hidden from the table');
        foreach ($rows as $row) {
            $this->assertStringContainsString('Повернуто', $this->squash($row->textContent));
        }

        $onlyDocument = $this->order(3800);
        (new TakeDeposit)($onlyDocument, DepositKind::Document, $this->manager, null, 'паспорт');
        $this->assertSame(['На руках лишився лише документ: паспорт. Грошей на руках немає.', 'document'], $this->heading($onlyDocument));
    }

    public function test_the_title_does_not_touch_the_table_of_the_body(): void
    {
        $order = $this->order(3700);
        $rows = [
            (new TakeDeposit)($order, DepositKind::Cash, $this->manager, 3700, null, now()->subDays(2)),
            (new TakeDeposit)($order, DepositKind::Document, $this->manager, null, 'паспорт', now()->subDay()),
        ];
        (new ReturnDeposit)($rows[0], $this->manager);
        $xp = $this->xpath($this->page($order));

        $table = $xp->query('//*[@data-card-block="deposit"]//table')->item(0);
        $this->assertSame(2, $xp->query('.//tr[@data-deposit-row]', $table)->length, 'returned and held rows both stay');
        $this->assertSame(0, $xp->query('.//*[@data-deposit-partner]', $table)->length, 'rows taken apart are not paired');
        $this->assertSame(1, $xp->query('.//*[@data-deposit-return]', $table)->length, 'the closed row has no buttons');
    }

    public function test_the_pair_is_read_narrowly(): void
    {
        $order = $this->order();
        $at = now();
        $a = (new TakeDeposit)($order, DepositKind::Cash, $this->manager, 100, null, $at);
        $b = (new TakeDeposit)($order, DepositKind::Cash, $this->manager, 100, null, $at);
        $c = (new TakeDeposit)($order, DepositKind::Document, $this->manager, null, 'паспорт', $at);

        $this->assertSame([], DepositSets::partners($order->fresh()->deposits), 'two money rows and a document at one time are not guessed into a pair');
        $this->assertNotNull($a->id + $b->id + $c->id);
    }

    public function test_the_list_says_that_two_rows_are_one_deposit(): void
    {
        $order = $this->order();
        $this->bundle($order);
        $this->actingAs($this->manager);

        $text = $this->squash($this->get(DepositResource::getUrl('index'))->assertOk()->getContent());

        $this->assertStringContainsString('одна застава разом із: Документ: Водійські права', $text);
        $this->assertStringContainsString('одна застава разом із: Готівка 1 900 грн', $text);
    }
}
