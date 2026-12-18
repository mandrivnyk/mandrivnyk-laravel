<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Models\CurrentShopSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-241: the width of the list on `/admin/orders` is the person's to move, it is
 * remembered in `users.orders_list_width`, and the columns shown by default are the six the
 * owner kept ("Телефон" is hidden until switched on).
 *
 * Border of the proof: markup, the stored value and the stylesheet. That the edge can be
 * grabbed and pulled with a mouse is seen in a browser.
 */
class OrdersListWidthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-673: as a member of staff with no language of his own sees the panel. The labels are
        // `__()` now, and this test builds the screen WITHOUT a request, so no middleware pins the
        // language and `app.locale` - `en`, the state nobody is ever in - would answer instead. Over
        // HTTP the panel pins it itself (SetAdminLocale), and `AdminLocaleTest` holds that `en` is
        // still what an untouched application says, so the pin stays here and not in `Tests\TestCase`.
        app()->setLocale((string) config('locales.default'));
    }

    private function order(): Order
    {
        $client = Client::create(['name' => 'Список Клієнт', 'phone' => '+38 (050) 100-20-41', 'phone_key' => '501002041', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '4000', 'discount_amount' => '0', 'shipping_amount' => '0', 'legacy_id' => null,
        ]);
    }

    private function index(User $user): string
    {
        return $this->actingAs($user)->get(OrderResource::getUrl('index'))->assertOk()->getContent();
    }

    /** @return list<string> */
    private function visibleLabels(): array
    {
        $columns = Livewire::test(ListOrders::class)->instance()->getTable()->getColumns();

        return array_values(array_map(
            fn ($column) => (string) $column->getLabel(),
            array_filter($columns, fn ($column) => ! $column->isToggledHiddenByDefault()),
        ));
    }

    /** The absolute number of queries one open of `/admin/orders` costs, one order (measured, see the report of P-241). */
    public function test_the_list_costs_this_many_queries(): void
    {
        $user = User::factory()->fullAccess()->create();
        $this->order();
        $this->actingAs($user);
        $this->get(OrderResource::getUrl('index'))->assertOk();

        app(OrderStatusLabels::class)->forget();
        app(CurrentShopSetting::class)->forget();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(OrderResource::getUrl('index'))->assertOk();

        $this->assertSame(6, count(DB::getQueryLog())); // P-286: was 4; the layout asks for the grid, one narrow query. P-382: was 5; the state of telling over the list, one query
    }

    public function test_by_default_the_list_has_the_new_width_and_nothing_pulled(): void
    {
        $css = file_get_contents(resource_path('css/filament/orders/order-card.css'));

        $this->assertStringContainsString('minmax(var(--adm-ord-min, 31rem), var(--adm-ord-max, 41rem))', $css);
        $this->assertStringNotContainsString('26rem', $css, 'the old width is gone');
        $this->assertStringNotContainsString('34rem', $css, 'the old width is gone');
        $this->assertSame(md5_file(resource_path('css/filament/orders/order-card.css')), md5_file(public_path('css/app/orders-order-card.css')), 'published copy is current (M-19)');

        $this->order();
        $html = $this->index(User::factory()->fullAccess()->create());
        $this->assertStringNotContainsString('style="--adm-ord-min', $html, 'nothing pulled, no inline width');
        $this->assertStringContainsString('adm-ord-list-edge', $html, 'the edge is there to be pulled');
    }

    public function test_by_default_exactly_six_columns_are_shown(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        $this->assertSame(['№', 'Дата', 'Клієнт', 'Сума', 'Умови', 'Статус'], $this->visibleLabels());
    }

    public function test_the_phone_column_is_still_there_and_switches_on_and_stays_on(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $this->order();

        $this->assertArrayHasKey('customer.phone', Livewire::test(ListOrders::class)->instance()->getTable()->getColumns());

        Livewire::test(ListOrders::class)->assertDontSee('050 100-20-41');
        // What the column switch sends: the whole column state, with the phone turned on.
        $state = Livewire::test(ListOrders::class)->instance()->getDefaultTableColumnState();
        $state = array_map(fn (array $column): array => $column['name'] === 'customer.phone' ? [...$column, 'isToggled' => true] : $column, $state);

        Livewire::test(ListOrders::class)
            ->call('applyTableColumnManager', $state)
            ->assertSee('050 100-20-41');

        // The choice is kept in the session: the next open of the list shows the column.
        Livewire::test(ListOrders::class)->assertSee('050 100-20-41');
    }

    public function test_pulling_the_edge_is_remembered_across_reloads_and_belongs_to_the_person(): void
    {
        $mine = User::factory()->fullAccess()->create();
        $other = User::factory()->fullAccess()->create();
        $this->order();

        $this->actingAs($mine);
        Livewire::test(ListOrders::class)->call('storeListWidth', 700)->assertReturned(true);

        $this->assertSame(700, $mine->fresh()->ordersListWidth());
        $this->assertStringContainsString('style="--adm-ord-min:min(700px, calc(100% - 38rem));--adm-ord-max:min(700px, calc(100% - 38rem))"', $this->index($mine->fresh()));

        $this->assertNull($other->fresh()->ordersListWidth());
        $this->assertStringNotContainsString('style="--adm-ord-min', $this->index($other->fresh()));
    }

    public function test_a_width_outside_the_range_is_refused_and_nothing_is_stored(): void
    {
        $user = User::factory()->fullAccess()->create();
        $this->actingAs($user);

        foreach ([0, 100, ListOrders::MIN_LIST_WIDTH - 1, ListOrders::MAX_LIST_WIDTH + 1, -5] as $bad) {
            Livewire::test(ListOrders::class)->call('storeListWidth', $bad)->assertReturned(false);
        }
        $this->assertNull($user->fresh()->ordersListWidth());

        Livewire::test(ListOrders::class)->call('storeListWidth', ListOrders::MIN_LIST_WIDTH)->assertReturned(true);
        $this->assertSame(ListOrders::MIN_LIST_WIDTH, $user->fresh()->ordersListWidth());
    }
}
