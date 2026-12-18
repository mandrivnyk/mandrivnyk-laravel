<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Models\CurrentShopSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\TestCase;

/**
 * docs/tasks/P-158-order-card-blocks.md: the order of the blocks of the card, and the
 * width switch remembered per user in `users.order_card_width`.
 *
 * Border of the proof: these tests read the markup and the stored value. That the
 * narrow card looks right on a wide monitor, and the button is reachable, is seen
 * in a browser.
 */
class OrderCardBlocksTest extends TestCase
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

    private function order(): Order
    {
        $client = Client::create(['name' => 'Блок Клієнт', 'phone' => '+38 (050) 100-20-31', 'phone_key' => '501002031', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '4000', 'discount_amount' => '0', 'shipping_amount' => '0', 'legacy_id' => null,
        ]);
    }

    private function page(User $user, Order $order): string
    {
        return $this->actingAs($user)->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    /** @return list<string> */
    private function titles(string $html): array
    {
        preg_match_all('/<h\d[^>]*fi-section-header-heading[^>]*>(.*?)<\/h\d>/s', $html, $m);

        // P-240: the title of the first block also carries the status and the buttons of the other steps;
        // the block is told by its own word.
        // P-254: the same for the facts of the "Клієнт" and "Застава" titles; the title is the span marked as such.
        return array_map(fn ($t) => preg_match('/<span[^>]*data-heading-title[^>]*>(.*?)<\/span>/s', $t, $title) ? trim(strip_tags($title[1])) : trim(strip_tags(preg_replace('/<span[^>]*(data-order-heading-status|data-order-transition-buttons).*?<\/span>/s', '', $t))), $m[1]);
    }

    public function test_the_blocks_stand_in_the_order_the_owner_reads_them(): void
    {
        $html = $this->page(User::factory()->fullAccess()->create(), $this->order());

        $this->assertSame(['Замовлення', 'Клієнт', 'Позиції', 'Застава', 'Доставка', 'Події'], $this->titles($html));
    }

    public function test_an_empty_delivery_stays_on_the_card_and_says_so(): void
    {
        $html = $this->page(User::factory()->fullAccess()->create(), $this->order());

        $this->assertContains('Доставка', $this->titles($html));
        $this->assertStringContainsString('fi-orders-delivery-unknown', $html);
    }

    public function test_the_content_of_the_blocks_is_still_there(): void
    {
        $html = preg_replace('/\s+/u', ' ', strip_tags($this->page(User::factory()->fullAccess()->create(), $this->order())));

        foreach (['Блок Клієнт', 'Оплата доставки', 'Знижка', 'Коментар'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_the_edit_button_is_still_the_first_thing_of_the_order_block(): void
    {
        $order = $this->order();
        $html = $this->page(User::factory()->fullAccess()->create(), $order);

        $this->assertSame(1, substr_count($html, 'data-order-edit'));
        $this->assertLessThan(strpos($html, 'fi-orders-facts'), strpos($html, 'data-order-edit'));
        // P-240: the buttons of the ladder moved into the title above the facts; the section "Перевести в стан" is gone.
        $this->assertStringNotContainsString('Перевести в стан', $html);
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

    /** One real POST to Livewire's update endpoint, as the browser sends it; the answer is all the browser gets. */
    private function press(string $snapshot): array
    {
        $response = $this->withHeaders(['X-Livewire' => 'true'])->postJson(
            app('livewire')->getUpdateUri(),
            ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => 'mountAction', 'params' => ['cardWidth', [], []]]]]]],
        )->assertOk();
        $component = $response->json('components.0');

        return ['snapshot' => $component['snapshot'], 'html' => $component['effects']['html'] ?? ''];
    }

    private function cardClass(string $html): string
    {
        preg_match_all('/class="[^"]*\badm-ord-card--(narrow|full)\b[^"]*"/', $html, $m);
        $this->assertCount(1, $m[1], 'exactly one width class on the card');

        return $m[1][0];
    }

    public function test_a_new_user_reads_the_narrow_card(): void
    {
        $html = $this->page(User::factory()->fullAccess()->create(), $this->order());

        $this->assertSame('narrow', $this->cardClass($html));
        $this->assertStringContainsString('На всю ширину', $html);
    }

    /**
     * The proof of P-158 reopened: the browser sends one POST and receives only the
     * component (no layout, no `fi-main`). The width has to be in that answer, both ways.
     */
    public function test_the_switch_changes_the_width_in_the_answer_to_the_press_without_a_new_page(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create();
        $page = $this->page($user, $order);
        $this->assertSame('narrow', $this->cardClass($page));

        $first = $this->press($this->snapshotOf($page));
        $this->assertStringNotContainsString('fi-main', $first['html'], 'the answer carries no layout: the class cannot live there');
        $this->assertSame('full', $this->cardClass($first['html']));
        $this->assertStringContainsString('Вузько', $first['html']);
        $this->assertSame('full', $user->fresh()->getRawOriginal('order_card_width'));

        $second = $this->press($first['snapshot']);
        $this->assertSame('narrow', $this->cardClass($second['html']));
        $this->assertStringContainsString('На всю ширину', $second['html']);
        $this->assertSame('narrow', $user->fresh()->getRawOriginal('order_card_width'));
    }

    public function test_the_switch_is_remembered_between_openings(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create();
        $this->press($this->snapshotOf($this->page($user, $order)));

        $this->assertSame('full', $this->cardClass($this->page($user->fresh(), $order)));
    }

    public function test_the_width_belongs_to_one_user(): void
    {
        $order = $this->order();
        $mine = User::factory()->fullAccess()->create();
        $other = User::factory()->fullAccess()->create();

        $this->press($this->snapshotOf($this->page($mine, $order)));

        $this->assertSame('full', $this->cardClass($this->page($mine->fresh(), $order)));
        $this->assertSame('narrow', $this->cardClass($this->page($other->fresh(), $order)));
        $this->assertSame('narrow', $other->fresh()->getRawOriginal('order_card_width'));
    }

    public function test_the_page_itself_always_stays_at_the_panels_width(): void
    {
        $html = $this->page(User::factory()->fullAccess()->create(), $this->order());

        $this->assertStringContainsString('fi-width-full', $html);
        $this->assertStringNotContainsString('fi-width-5xl', $html);
    }

    public function test_narrow_stands_at_the_left_edge_and_full_adds_nothing(): void
    {
        $css = file_get_contents(public_path('css/app/orders-order-card.css'));

        preg_match('/\.adm-ord-card--narrow\s*\{([^}]*)\}/', $css, $m);
        $this->assertNotEmpty($m, 'narrow has a rule');
        $this->assertStringContainsString('max-width: 64rem', $m[1]);
        $this->assertMatchesRegularExpression('/margin-inline:\s*0\s+auto/', $m[1], 'left edge, not centred');
        $this->assertStringNotContainsString('.adm-ord-card--full', $css, 'full is the panel as it was');
        $this->assertSame(md5_file(resource_path('css/filament/orders/order-card.css')), md5_file(public_path('css/app/orders-order-card.css')), 'published copy is current (M-19)');
    }

    public function test_the_value_is_a_named_column_and_not_a_bag(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'order_card_width'));
        foreach (['preferences', 'settings', 'ui_settings', 'options', 'meta'] as $bag) {
            $this->assertFalse(Schema::hasColumn('users', $bag), $bag);
        }
        $this->assertNotContains('order_card_width', (new User)->getFillable(), 'only the card\'s own switch writes it');
    }

    /**
     * P-159: the card's view page costs this many queries with one item and one event.
     * Measured before the order of the blocks became a stored value; the order reads
     * from the user the request already holds, so it must not move.
     */
    public function test_the_page_costs_the_queries_it_cost_before_the_order_was_stored(): void
    {
        $user = User::factory()->fullAccess()->create();
        $order = $this->order();
        $this->actingAs($user);
        app(OrderStatusLabels::class)->forget();
        app(CurrentShopSetting::class)->forget();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        // P-168: the deposit block reads the order's deposits, one more query, whatever their number.
        $this->assertSame(7, $n); // P-286: was 6; the layout asks for the grid, one narrow query
    }

    /** @return list<string> the data-card-block keys, in the order the markup carries them */
    private function keys(string $html): array
    {
        preg_match_all('/data-card-block="([a-z]+)"/', $html, $m);

        return $m[1];
    }

    private function drop(User $user, Order $order, array $keys): mixed
    {
        $this->actingAs($user);

        return Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->call('reorderCardBlocks', $keys);
    }

    public function test_a_dragged_order_is_stored_and_seen_after_a_reload(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create();

        $this->drop($user, $order, ['items', 'order', 'client', 'deposit', 'delivery', 'events'])->assertReturned(true);

        $this->assertSame('items,order,client,deposit,delivery,events', $user->fresh()->getRawOriginal('order_card_blocks'));
        $html = $this->page($user->fresh(), $order);
        $this->assertSame(['Позиції', 'Замовлення', 'Клієнт', 'Застава', 'Доставка', 'Події'], $this->titles($html));
        $this->assertSame(['items', 'order', 'client', 'deposit', 'delivery', 'events'], $this->keys($html));
    }

    public function test_the_order_belongs_to_one_user(): void
    {
        $order = $this->order();
        $mine = User::factory()->fullAccess()->create();
        $other = User::factory()->fullAccess()->create();

        $this->drop($mine, $order, ['events', 'delivery', 'deposit', 'items', 'client', 'order']);

        $this->assertSame(['events', 'delivery', 'deposit', 'items', 'client', 'order'], $this->keys($this->page($mine->fresh(), $order)));
        $this->assertSame(['order', 'client', 'items', 'deposit', 'delivery', 'events'], $this->keys($this->page($other->fresh(), $order)));
        $this->assertSame('order,client,items,deposit,delivery,events', $other->fresh()->getRawOriginal('order_card_blocks'));
    }

    public function test_reset_brings_back_the_order_of_p158(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create();
        $this->drop($user, $order, ['events', 'delivery', 'deposit', 'items', 'client', 'order']);
        $this->assertSame('events,delivery,deposit,items,client,order', $user->fresh()->getRawOriginal('order_card_blocks'), 'it stood elsewhere before the reset');

        $this->actingAs($user->fresh());
        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->callAction('resetCardBlocks');

        $this->assertSame('order,client,items,deposit,delivery,events', $user->fresh()->getRawOriginal('order_card_blocks'));
        $this->assertSame(['Замовлення', 'Клієнт', 'Позиції', 'Застава', 'Доставка', 'Події'], $this->titles($this->page($user->fresh(), $order)));
    }

    public function test_a_new_user_reads_the_default_order_not_an_empty_one(): void
    {
        $user = User::factory()->fullAccess()->create();

        $this->assertSame('order,client,items,deposit,delivery,events', User::query()->whereKey($user->id)->value('order_card_blocks'));
        $this->assertSame(['order', 'client', 'items', 'deposit', 'delivery', 'events'], $this->keys($this->page($user, $this->order())));
    }

    public function test_a_refused_drop_stores_nothing_and_says_so(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create();

        foreach ([
            ['order', 'client', 'items'],
            ['order', 'client', 'items', 'deposit', 'delivery', 'events', 'extra'],
            ['order', 'order', 'items', 'deposit', 'delivery', 'events'],
            ['order', 'client', 'items', 'deposit', 'delivery', 'nonsense'],
            [],
        ] as $submitted) {
            $this->drop($user, $order, $submitted)
                ->assertReturned(false)
                ->assertNotified('Порядок не збережено');
        }

        $this->assertSame('order,client,items,deposit,delivery,events', $user->fresh()->getRawOriginal('order_card_blocks'));
    }

    public function test_a_drop_that_could_not_be_written_says_so_and_stores_nothing(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create();
        User::saving(function (): void {
            throw new \RuntimeException('the write failed');
        });

        try {
            $this->drop($user, $order, ['items', 'order', 'client', 'deposit', 'delivery', 'events'])
                ->assertReturned(false)
                ->assertNotified('Порядок не збережено');
        } finally {
            User::flushEventListeners();
            User::clearBootedModels();
        }

        $this->assertSame('order,client,items,deposit,delivery,events', $user->fresh()->getRawOriginal('order_card_blocks'));
    }

    public function test_the_screen_puts_the_blocks_back_unless_the_server_answered_true(): void
    {
        $html = html_entity_decode($this->page(User::factory()->fullAccess()->create(), $this->order()), ENT_QUOTES);

        $this->assertStringContainsString('reorderCardBlocks', $html);
        $this->assertStringContainsString('=== true', $html);
        $this->assertStringContainsString('if (! saved)', $html);
    }

    public function test_no_block_can_be_hidden(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create();

        foreach (['order', '', 'items,items', 'nonsense', 'events,delivery'] as $stored) {
            DB::table('users')->where('id', $user->id)->update(['order_card_blocks' => $stored]);
            $keys = $this->keys($this->page($user->fresh(), $order));
            $this->assertCount(6, $keys, "stored: '$stored'");
            $this->assertSame(6, count(array_unique($keys)));
            $this->assertEqualsCanonicalizing(['Замовлення', 'Клієнт', 'Позиції', 'Застава', 'Доставка', 'Події'], $this->titles($this->page($user->fresh(), $order)));
        }
    }

    public function test_the_order_is_a_second_named_column_and_not_a_bag(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'order_card_blocks'));
        $this->assertTrue(Schema::hasColumn('users', 'order_card_width'), 'the first named value is still there');
        foreach (['preferences', 'settings', 'ui_settings', 'options', 'meta', 'ui_state'] as $bag) {
            $this->assertFalse(Schema::hasColumn('users', $bag), $bag);
        }
        $this->assertNotContains('order_card_blocks', (new User)->getFillable());
    }

    /** P-211: the title said "not saved"; what the person reads under it is that the blocks went back, and why. */
    public function test_a_refused_drop_tells_that_the_blocks_went_back_and_why(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create();

        $this->drop($user, $order, ['order', 'client'])->assertReturned(false);

        $this->assertNotificationBody('Порядок не збережено', 'Блоки повернуто на місце', 'список не збігається з блоками картки');
    }

    public function test_a_drop_that_could_not_be_written_tells_that_the_blocks_went_back_and_to_try_again(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create();
        User::saving(function (): void {
            throw new \RuntimeException('the write failed');
        });

        try {
            $this->drop($user, $order, ['items', 'order', 'client', 'deposit', 'delivery', 'events'])->assertReturned(false);
            $this->assertNotificationBody('Порядок не збережено', 'Блоки повернуто на місце', 'Спробуйте ще раз');
        } finally {
            User::flushEventListeners();
            User::clearBootedModels();
        }
    }
}
