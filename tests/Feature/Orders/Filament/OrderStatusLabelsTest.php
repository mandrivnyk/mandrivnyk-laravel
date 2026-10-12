<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\OrderStatusesAreFixed;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\OrderStatusLabels\OrderStatusLabelResource;
use App\Modules\Orders\Filament\Resources\OrderStatusLabels\Pages\ListOrderStatusLabels;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderStatusLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-91-editable-statuses.md: the caption of a status is data the
 * owner edits; the code stays in code. The main path goes over real HTTP, as in
 * P-84: the page is fetched and its Livewire snapshot is posted back.
 */
class OrderStatusLabelsTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        return User::factory()->fullAccess()->create();
    }

    private function order(OrderStatus $status = OrderStatus::Request): Order
    {
        $client = Client::create(['name' => 'Підписи Клієнт', 'phone' => '+38 (050) 100-20-31', 'phone_key' => '501002031', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => $status, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    /** A caption saved through the model, so the per-request cache is dropped as it is in the admin. */
    private function set(string|OrderStatus $code, array $fields): void
    {
        OrderStatusLabel::where('code', $code instanceof OrderStatus ? $code->value : $code)->sole()->update($fields);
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

    private function livewirePost(string $snapshot, array $calls, array $updates = []): array
    {
        $response = $this->withHeaders(['X-Livewire' => 'true'])->postJson(
            app('livewire')->getUpdateUri(),
            ['components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => $calls]]],
        )->assertOk();
        $component = $response->json('components.0');

        return ['snapshot' => $component['snapshot'], 'html' => $component['effects']['html'] ?? ''];
    }

    /** Edits a caption through the real edit page: GET, then one POST of the changed fields and `save`. */
    private function edit(OrderStatus $status, array $fields): void
    {
        $label = OrderStatusLabel::where('code', $status->value)->firstOrFail();
        $html = $this->get(OrderStatusLabelResource::getUrl('edit', ['record' => $label]))->assertOk()->getContent();
        $updates = [];
        foreach ($fields as $name => $value) {
            $updates["data.{$name}"] = $value;
        }
        $this->livewirePost($this->snapshotOf($html, 'EditOrderStatusLabel'), [['path' => '', 'method' => 'save', 'params' => []]], $updates);
    }

    private function text(string $html): string
    {
        return preg_replace('/\s+/u', ' ', trim(strip_tags(html_entity_decode($html, ENT_QUOTES))));
    }

    /** @return list<string> */
    private function buttonLabels(string $html): array
    {
        preg_match_all('/<button[^>]*fi-orders-transition__button[^>]*>(.*?)<\/button>/su', $html, $m);

        return array_map(fn ($l) => $this->text($l), $m[1]);
    }

    private function cardStatus(string $html): string
    {
        preg_match('/data-order-heading-status[^>]*>(.*?)<\/span>/su', $html, $m);

        return $this->text($m[1]);
    }

    public function test_the_seven_codes_come_with_the_words_the_card_already_said(): void
    {
        $this->assertSame(7, OrderStatusLabel::count());
        $this->assertSame(
            ['Заявка', 'У роботі', 'Підтверджено по телефону', 'Оплачена бронь', 'Видано', 'Відправлено', 'Здано'],
            array_map(fn (OrderStatus $s) => OrderCardPresenter::statusLabel($s), OrderStatus::cases()),
        );
    }

    public function test_name_colour_and_order_change_over_http(): void
    {
        $this->actingAs($this->manager());

        $this->edit(OrderStatus::Issued, ['name_uk' => 'Віддали клієнту', 'color' => 'success', 'icon' => 'heroicon-o-truck', 'sort_order' => 0]);

        $row = OrderStatusLabel::where('code', 'issued')->sole();
        $this->assertSame('Віддали клієнту', $row->name_uk);
        $this->assertSame('success', $row->color);
        $this->assertSame('heroicon-o-truck', $row->icon);
        $this->assertSame(0, $row->sort_order);
        $this->assertSame('Віддали клієнту', OrderCardPresenter::statusLabel(OrderStatus::Issued));
        $this->assertSame('success', OrderCardPresenter::statusColor(OrderStatus::Issued));

        $buttons = $this->buttonLabels($this->get(OrderResource::getUrl('view', ['record' => $this->order()]))->getContent());
        $this->assertSame('Віддали клієнту', $buttons[0], 'order 0 puts it first');
    }

    public function test_a_renamed_status_reads_the_same_on_the_button_in_the_journal_in_the_card_and_in_the_list(): void
    {
        $this->actingAs($this->manager());
        $this->edit(OrderStatus::Issued, ['name_uk' => 'Віддали клієнту']);

        $order = $this->order();
        $html = $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        $labels = $this->buttonLabels($html);
        $this->assertContains('Віддали клієнту', $labels);
        $button = $labels[array_search('Віддали клієнту', $labels, true)];

        $mounted = $this->livewirePost($this->snapshotOf($html, 'ViewOrder'), [['path' => '', 'method' => 'mountAction', 'params' => ['transition', ['status' => 'issued'], []]]]);
        $result = $this->livewirePost($mounted['snapshot'], [['path' => '', 'method' => 'callMountedAction', 'params' => [[]]]]);

        $this->assertSame($button, $this->cardStatus($result['html']), 'card says what the button said');
        $this->assertStringContainsString("Заявка → {$button} |", $this->text(str_replace('</td>', ' | ', $result['html'])), 'journal says it too');

        $list = $this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent();
        $this->assertStringContainsString($button, $this->text($list), 'and the list');
    }

    public function test_without_a_caption_the_code_is_shown_not_emptiness_and_not_a_made_up_name(): void
    {
        $this->actingAs($this->manager());

        $this->set('issued', ['name_uk' => '   ']);
        $this->assertSame('issued', OrderCardPresenter::statusLabel(OrderStatus::Issued));

        DB::table('order_status_labels')->where('code', 'shipped')->delete();
        app(OrderStatusLabels::class)->forget();
        $this->assertSame('shipped', OrderCardPresenter::statusLabel(OrderStatus::Shipped));

        app(OrderStatusLabels::class)->forget();
        $labels = $this->buttonLabels($this->get(OrderResource::getUrl('view', ['record' => $this->order()]))->getContent());
        $this->assertContains('issued', $labels);
        $this->assertContains('shipped', $labels);
        $this->assertCount(6, $labels);
        $this->assertNotContains('', $labels);
    }

    public function test_the_name_has_two_languages_and_the_interface_language_picks_one(): void
    {
        $this->actingAs($this->manager());
        $this->edit(OrderStatus::Paid, ['name_uk' => 'Оплачено', 'name_ru' => 'Оплачено (ру)']);

        App::setLocale('uk');
        $this->assertSame('Оплачено', OrderCardPresenter::statusLabel(OrderStatus::Paid));

        App::setLocale('ru');
        $this->assertSame('Оплачено (ру)', OrderCardPresenter::statusLabel(OrderStatus::Paid));
        // P-97: the panel pins its own request to uk, so the ru caption is no longer
        // reachable over HTTP; the rule above still holds and is tested on the presenter.
        $this->assertContains('Оплачено', $this->buttonLabels($this->get(OrderResource::getUrl('view', ['record' => $this->order()]))->getContent()));

        // The request above left this process in uk, as a panel request does; back to ru for the rule.
        App::setLocale('ru');
        $this->set('paid', ['name_ru' => null]);
        $this->assertSame('paid', OrderCardPresenter::statusLabel(OrderStatus::Paid), 'no ru name: the code, not the uk name');
    }

    public function test_the_screen_says_rename_yes_new_status_no_and_offers_no_way_to_create(): void
    {
        $this->actingAs($this->manager());

        $html = $this->get(OrderStatusLabelResource::getUrl('index'))->assertOk()->getContent();
        $text = $this->text($html);

        $this->assertStringContainsString('Перейменувати статус можна, завести новий', $text);
        $this->assertStringContainsString('ADR 0010', $text);
        $this->assertStringContainsString('зміна цього рішення', $text);
        $this->assertDoesNotMatchRegularExpression('/(Створити|Додати|Новий|New)\s+статус/iu', $text);
        $this->assertStringNotContainsString('mountAction(&#039;create&#039;', $html);

        $this->assertArrayNotHasKey('create', OrderStatusLabelResource::getPages());
        $this->get('/admin/order-status-labels/create')->assertNotFound();
        $this->assertFalse(OrderStatusLabelResource::canCreate());
        Livewire::test(ListOrderStatusLabels::class)->assertActionDoesNotExist('create')->assertTableActionDoesNotExist('delete');
    }

    public function test_a_forged_request_to_create_delete_or_recode_a_status_is_refused_by_the_server(): void
    {
        $manager = $this->manager();
        $this->actingAs($manager);
        $label = OrderStatusLabel::where('code', 'paid')->sole();

        $this->assertFalse($manager->can('create', OrderStatusLabel::class));
        $this->assertFalse($manager->can('delete', $label));
        $this->assertTrue($manager->can('update', $label));
        $this->assertFalse(Gate::forUser(User::factory()->staff()->create())->allows('update', $label));

        try {
            OrderStatusLabel::create(['name_uk' => 'Скасовано']);
            $this->fail('a status without a code of the enum was created');
        } catch (OrderStatusesAreFixed $e) {
            $this->assertSame(OrderStatusesAreFixed::MESSAGE, $e->getMessage());
        }
        $this->assertThrows(fn () => OrderStatusLabel::forceCreate(['code' => 'cancelled', 'name_uk' => 'Скасовано']), OrderStatusesAreFixed::class);
        $this->assertThrows(fn () => $label->delete(), OrderStatusesAreFixed::class);
        $this->assertThrows(fn () => $label->forceFill(['code' => 'cancelled'])->save(), OrderStatusesAreFixed::class);

        $this->edit(OrderStatus::Paid, ['code' => 'cancelled', 'name_uk' => 'Лише назва']);
        $this->assertSame(7, OrderStatusLabel::count());
        $this->assertSame(0, OrderStatusLabel::where('code', 'cancelled')->count());
        $this->assertSame('Лише назва', OrderStatusLabel::where('code', 'paid')->sole()->name_uk, 'the name went through, the code did not');
    }

    public function test_only_full_access_reaches_the_screen(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $this->get(OrderStatusLabelResource::getUrl('index'))->assertForbidden();

        $this->actingAs($this->manager());
        $this->get(OrderStatusLabelResource::getUrl('index'))->assertOk();
    }

    /** The one test the card cannot do without: a caption is read by the eye and by nothing else. */
    public function test_no_rule_reads_a_caption_so_renaming_changes_nothing_but_the_words(): void
    {
        $manager = $this->manager();
        $staff = User::factory()->staff()->create();
        $order = $this->order();

        $rules = function () use ($manager, $staff, $order): array {
            return [
                'booking' => array_map(fn (OrderStatus $s) => CreateOrder::bookingStatus($s)->value, OrderStatus::cases()),
                'manager' => $manager->can('transition', $order),
                'staff' => $staff->can('transition', $order),
                'prepayment' => OrderCardPresenter::prepayment('2300'),
                'targets' => collect(OrderCardPresenter::transitionTargets($order))->map->value->sort()->values()->all(),
                'refusal' => OrderCardPresenter::transitionRefusal($order),
            ];
        };

        $before = $rules();

        foreach (OrderStatus::cases() as $s) {
            $this->set($s->value, [
                'name_uk' => "ПЕРЕЙМЕНОВАНО {$s->value}", 'name_ru' => "РУ {$s->value}", 'color' => 'danger', 'icon' => 'heroicon-o-flag', 'sort_order' => 99 - array_search($s, OrderStatus::cases(), true),
            ]);
        }
        $this->assertSame('ПЕРЕЙМЕНОВАНО paid', OrderCardPresenter::statusLabel(OrderStatus::Paid), 'the words did change');

        $this->assertSame($before, $rules());

        $event = (new TransitionOrder)($order, OrderStatus::Paid, $manager);
        $this->assertSame('paid', $event->to_status->value);
        $this->assertSame('paid', DB::table('orders')->where('id', $order->id)->value('status'));
        $this->assertSame('paid', DB::table('order_events')->where('id', $event->id)->value('to_status'));
        $this->assertSame(1, OrderEvent::where('order_id', $order->id)->count());
    }

    public function test_the_code_that_decides_never_touches_the_captions(): void
    {
        $files = [
            'app/Modules/Orders/Enums/OrderStatus.php',
            'app/Modules/Orders/Actions/TransitionOrder.php',
            'app/Modules/Orders/Actions/CreateOrder.php',
            'app/Modules/Orders/Policies/OrderPolicy.php',
            'app/Modules/Orders/Exceptions/ImportedOrderIsReadOnly.php',
            'app/Modules/Orders/Models/Order.php',
            'app/Modules/Orders/Models/OrderEvent.php',
        ];
        foreach (glob(base_path('app/Modules/Orders/Etl/*.php')) as $etl) {
            $files[] = str_replace(base_path().'/', '', $etl);
        }
        foreach (glob(base_path('app/Modules/Rental/Enums/*.php')) as $enum) {
            $files[] = str_replace(base_path().'/', '', $enum);
        }

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/OrderStatusLabel|statusLabel|order_status_labels/', file_get_contents(base_path($file)), "{$file} reads a caption");
        }
    }
}
