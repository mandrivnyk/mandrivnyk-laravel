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
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Filament\Resources\Deposits\DepositResource;
use App\Modules\Rental\Filament\Resources\Deposits\Pages\ListDeposits;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\Models\FleetUnit;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\Concerns\MakesDepositFixtures;
use Tests\TestCase;

/**
 * P-168: the order card's deposit block and the list of deposits on hand. The main path goes over
 * real HTTP (the page is fetched, its Livewire snapshot is posted back); `Livewire::test()` only
 * checks the row actions of the list.
 */
class DepositScreenTest extends TestCase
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

    private function order(string $name = 'Іван Петренко', int $price = 3800, bool $issued = true): Order
    {
        static $n = 0;
        $n++;
        $client = Client::create(['name' => $name, 'phone' => sprintf('+38 (067) 123-%04d', $n), 'phone_key' => sprintf('67123%04d', $n), 'source_site' => 'prokat']);
        $line = ['product_id' => $this->depositProduct("s{$n}", ['used' => $price])->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1];

        $order = (new CreateOrder)($this->manager, $client->id, null, [$line])->order->fresh();

        return $issued ? $this->markIssued($order) : $order;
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

    private function text(string $html): string
    {
        return preg_replace('/\s+/u', ' ', trim(strip_tags(html_entity_decode($html, ENT_QUOTES))));
    }

    private function viewUrl(Order $order): string
    {
        return OrderResource::getUrl('view', ['record' => $order]);
    }

    public function test_the_card_takes_a_deposit_over_http_and_shows_it_at_once(): void
    {
        $order = $this->order();
        $this->actingAs($this->manager);

        $page = $this->get($this->viewUrl($order))->assertOk()->getContent();
        $this->assertStringContainsString('data-deposit-none-taken', $page);
        $this->assertStringContainsString('data-deposit-take', $page, 'the button is drawn for a role that may write, on our own order');
        $snapshot = $this->snapshotOf($page, 'ViewOrder');

        $mounted = $this->lw($snapshot, [['path' => '', 'method' => 'mountAction', 'params' => ['takeDeposit', [], []]]]);
        $this->assertStringContainsString('"amount":3800', $mounted['snapshot'], 'the amount field is offered with what the rule expects');
        $done = $this->lw($mounted['snapshot'], [['path' => '', 'method' => 'callMountedAction', 'params' => [[]]]], [
            'mountedActions.0.data.kind' => 'cash',
            'mountedActions.0.data.amount' => '3800',
        ]);

        $deposit = Deposit::sole();
        $this->assertSame($order->id, $deposit->order_id);
        $this->assertSame(DepositStatus::Held, $deposit->status);
        $this->assertSame('3800.00', $deposit->held_amount);
        $this->assertSame($this->manager->id, $deposit->held_by);
        $text = $this->text($done['html']);
        $this->assertStringContainsString('Готівка 3 800 грн', $text);
        $this->assertStringContainsString($this->manager->name, $text);
        $this->assertStringContainsString('Заставу взято', $text, 'the journal block has the event in the same response');
        $this->assertStringNotContainsString('Заставу ще не взято', $text);
    }

    public function test_the_card_refuses_a_deposit_before_the_issue_over_http_and_says_why(): void
    {
        $order = $this->order(issued: false);
        $this->actingAs($this->manager);

        $page = $this->get($this->viewUrl($order))->assertOk()->getContent();
        $mounted = $this->lw($this->snapshotOf($page, 'ViewOrder'), [['path' => '', 'method' => 'mountAction', 'params' => ['takeDeposit', [], []]]]);
        $response = $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => $mounted['snapshot'],
            'updates' => ['mountedActions.0.data.kind' => 'cash', 'mountedActions.0.data.amount' => '3800'],
            'calls' => [['path' => '', 'method' => 'callMountedAction', 'params' => [[]]]],
        ]]])->assertOk();

        $this->assertSame(0, Deposit::count());
        // Filament 5.12 (03.12) changed the transport, and with it what an HTTP response can be asked. A sent
        // notification is pushed into `NotificationMailbox`, whose scope follows the SESSION, and the Livewire
        // response no longer dispatches `notificationsSent` - only the listener for that event is left in the
        // component. So the response carries no trace of the notification at all, neither the event it used to
        // carry nor the text, and the mailbox cannot be read from this process's scope either.
        //
        // What this request still proves on its own is the refusal: no deposit was written. That the PERSON is
        // told, and in which words, is proved right below on the same action - which is where it always was.

        // The wording itself: the response leaves no trace of it, so the text is read through the component.
        Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->callAction('takeDeposit', ['kind' => 'cash', 'amount' => 3800])
            ->assertNotified(Notification::make()->danger()->title('Заставу не взято')
                ->body(DepositRefused::beforeIssue()->getMessage())->persistent());
        $this->assertSame(0, Deposit::count());
    }

    public function test_the_card_returns_a_deposit_over_http(): void
    {
        $order = $this->order();
        $deposit = (new TakeDeposit)($order, DepositKind::Cash, $this->manager, 3800);
        $this->actingAs($this->manager);

        $page = $this->get($this->viewUrl($order))->assertOk()->getContent();
        $this->assertStringContainsString('data-deposit-return', $page);
        $this->assertStringContainsString('data-deposit-withhold', $page);
        $mounted = $this->lw($this->snapshotOf($page, 'ViewOrder'), [['path' => '', 'method' => 'mountAction', 'params' => ['returnDeposit', ['deposit' => $deposit->id], []]]]);
        $done = $this->lw($mounted['snapshot'], [['path' => '', 'method' => 'callMountedAction', 'params' => [[]]]]);

        $this->assertSame(DepositStatus::Returned, $deposit->fresh()->status);
        $this->assertStringNotContainsString('data-deposit-return', $done['html'], 'a closed deposit has no buttons');
        $this->assertStringContainsString('Повернуто 3 800 грн', $this->text($done['html']));
    }

    public function test_a_document_has_no_withhold_button(): void
    {
        $order = $this->order();
        (new TakeDeposit)($order, DepositKind::Document, $this->manager, null, 'Паспорт');
        $this->actingAs($this->manager);

        $page = $this->get($this->viewUrl($order))->assertOk()->getContent();

        $this->assertStringContainsString('data-deposit-return', $page);
        $this->assertStringNotContainsString('data-deposit-withhold', $page);
    }

    public function test_an_imported_order_has_no_deposit_buttons(): void
    {
        $order = $this->order();
        $order->update(['legacy_id' => 901]);
        $this->actingAs($this->manager);

        $page = $this->get($this->viewUrl($order))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-deposit-take', $page);
    }

    public function test_the_list_shows_what_is_on_hand_and_how_much_and_hides_the_closed(): void
    {
        $a = (new TakeDeposit)($this->order('Перший Клієнт'), DepositKind::Cash, $this->manager, 3800);
        $b = (new TakeDeposit)($this->order('Другий Клієнт', 1000), DepositKind::Transfer, $this->manager, 1000);
        (new TakeDeposit)($this->order('Третій Клієнт'), DepositKind::Document, $this->manager, null, 'Паспорт');
        $closed = (new TakeDeposit)($this->order('Закритий Клієнт'), DepositKind::Cash, $this->manager, 777);
        (new ReturnDeposit)($closed, $this->manager);
        $this->actingAs($this->manager);

        $html = $this->get(DepositResource::getUrl('index'))->assertOk()->getContent();
        $text = $this->text($html);

        $this->assertStringContainsString('На руках: 4 800 грн (2 шт.), документів: 1.', $text, 'held only: 3800 + 1000, the closed 777 is not on hand');
        foreach (['Перший Клієнт', 'Другий Клієнт', 'Третій Клієнт'] as $name) {
            $this->assertStringContainsString($name, $text);
        }
        $this->assertStringNotContainsString('Закритий Клієнт', $text);
        $this->assertStringContainsString('Документ: Паспорт', $text);
        $this->assertStringContainsString($this->manager->name, $text);
        $this->assertStringContainsString(OrderResource::getUrl('view', ['record' => $a->order_id]), $html, 'the row leads to the order');
        $this->assertNotNull($b);
    }

    public function test_the_list_is_for_full_access_only(): void
    {
        $this->actingAs(User::factory()->staff()->create());

        $this->get(DepositResource::getUrl('index'))->assertForbidden();
    }

    public function test_the_row_actions_of_the_list_return_and_withhold(): void
    {
        $returned = (new TakeDeposit)($this->order(), DepositKind::Cash, $this->manager, 3800);
        $kept = (new TakeDeposit)($this->order(), DepositKind::Cash, $this->manager, 3800);
        $doc = (new TakeDeposit)($this->order(), DepositKind::Document, $this->manager, null, 'Паспорт');
        $product = $this->depositProduct('lamp', ['used' => 100], ['tracks_units' => true]);
        $unit = FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => 'INV-LAMP', 'size' => 'M',
            'current_location_id' => $this->depositLocation()->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => now()->toDateString(),
        ]);
        $this->actingAs($this->manager);

        Livewire::test(ListDeposits::class)
            ->assertTableActionVisible('returnDeposit', $returned)
            ->assertTableActionHidden('withholdDeposit', $doc)
            ->callTableAction('returnDeposit', $returned)
            ->assertHasNoTableActionErrors()
            ->callTableAction('withholdDeposit', $kept, ['returned_amount' => 3000, 'reason' => 'пошкоджено', 'unit_id' => $unit->id])
            ->assertHasNoTableActionErrors();

        $this->assertSame(DepositStatus::Returned, $returned->fresh()->status);
        $kept = $kept->fresh();
        $this->assertSame(DepositStatus::PartiallyReturned, $kept->status);
        $this->assertSame('800.00', $kept->withheld_amount);
        $this->assertSame($unit->id, $kept->withheld_fleet_unit_id);
        $this->assertSame(
            [OrderEventType::DepositReturned, OrderEventType::DepositWithheld],
            OrderEvent::whereIn('type', ['deposit_returned', 'deposit_withheld'])->orderBy('id')->get()->map(fn ($e) => $e->type)->all(),
        );
        $this->assertSame([$this->manager->id], OrderEvent::whereIn('type', ['deposit_returned', 'deposit_withheld'])->pluck('actor_id')->unique()->values()->all());
    }

    public function test_withholding_through_the_form_without_a_reason_is_stopped_by_the_form(): void
    {
        $kept = (new TakeDeposit)($this->order(), DepositKind::Cash, $this->manager, 3800);
        $this->actingAs($this->manager);

        Livewire::test(ListDeposits::class)
            ->callTableAction('withholdDeposit', $kept, ['returned_amount' => 3000, 'reason' => '', 'unit_id' => null])
            ->assertHasTableActionErrors(['reason' => 'required', 'unit_id' => 'required']);

        $this->assertSame(DepositStatus::Held, $kept->fresh()->status);
    }

    public function test_the_card_costs_the_same_queries_for_one_deposit_and_for_three(): void
    {
        $this->actingAs($this->manager);
        $one = $this->order();
        (new ReturnDeposit)((new TakeDeposit)($one, DepositKind::Cash, $this->manager, 100), User::factory()->fullAccess()->create());
        $three = $this->order();
        foreach ([100, 200, 300] as $sum) {
            (new ReturnDeposit)((new TakeDeposit)($three, DepositKind::Cash, $this->manager, $sum), User::factory()->fullAccess()->create());
        }

        $count = function (Order $order): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($this->viewUrl($order))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $count($one);
        $this->assertSame($count($one), $count($three));
    }

    /** P-211: the card's buttons carry the deposit id; closed in another tab, the person reads that it is closed already. */
    public function test_a_stale_card_tells_the_person_the_deposit_is_closed_already(): void
    {
        $order = $this->order();
        $deposit = (new TakeDeposit)($order, DepositKind::Cash, $this->manager, 3800);
        $this->actingAs($this->manager);
        $page = Livewire::test(ViewOrder::class, ['record' => $order->id]);
        (new ReturnDeposit)($deposit, $this->manager);

        $page->callAction('returnDeposit', [], ['deposit' => $deposit->id]);
        $this->assertNotificationBody('Заставу не повернуто', 'Заставу вже закрито або ще не взято', 'лише ту, що на руках');

        $page->callAction('withholdDeposit', ['returned_amount' => 0, 'reason' => 'пошкоджено', 'unit_id' => $this->depositUnit()->id], ['deposit' => $deposit->id]);
        $this->assertNotificationBody('Заставу не утримано', 'Заставу вже закрито або ще не взято', 'лише ту, що на руках');
    }

    /** P-211: returning the whole sum is not a withholding; the person is told to use the return. */
    public function test_withholding_nothing_tells_the_person_it_is_a_full_return(): void
    {
        $deposit = (new TakeDeposit)($this->order(), DepositKind::Cash, $this->manager, 3800);
        $this->actingAs($this->manager);

        Livewire::test(ListDeposits::class)
            ->callTableAction('withholdDeposit', $deposit, ['returned_amount' => 3800, 'reason' => 'пошкоджено', 'unit_id' => $this->depositUnit()->id]);

        $this->assertNotificationBody('Заставу не утримано', 'Утримувати нічого', 'Це повне повернення');
        $this->assertSame(DepositStatus::Held, $deposit->fresh()->status);
    }

    private function depositUnit(): FleetUnit
    {
        static $n = 0;
        $n++;
        $product = $this->depositProduct("unit-tracked-{$n}", ['used' => 100], ['tracks_units' => true]);

        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => "DU-{$n}", 'size' => 'M',
            'current_location_id' => $this->depositLocation()->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => now()->toDateString(),
        ]);
    }
}
