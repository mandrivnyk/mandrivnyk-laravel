<?php

namespace Tests\Feature\Orders\Filament;

use App\Enums\OrderCardWidth;
use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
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
    use RefreshDatabase;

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

        return array_map(fn ($t) => trim(strip_tags($t)), $m[1]);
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

        foreach (['Блок Клієнт', 'Вартість доставки', 'Знижка', 'Коментар', 'Перевести в стан'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_the_edit_button_is_still_the_first_thing_of_the_order_block(): void
    {
        $order = $this->order();
        $html = $this->page(User::factory()->fullAccess()->create(), $order);

        $this->assertSame(1, substr_count($html, 'data-order-edit'));
        $this->assertLessThan(strpos($html, 'fi-orders-facts'), strpos($html, 'data-order-edit'));
        $this->assertLessThan(strpos($html, 'fi-orders-transition__title'), strpos($html, 'data-order-edit'));
    }

    public function test_a_new_user_reads_the_narrow_card(): void
    {
        $user = User::factory()->fullAccess()->create();

        $html = $this->page($user, $this->order());

        $this->assertStringContainsString('fi-width-'.OrderCardWidth::Narrow->contentWidth()->value, $html);
        $this->assertStringNotContainsString('fi-width-full', $html);
        $this->assertStringContainsString('На всю ширину', $html);
    }

    public function test_the_switch_changes_the_width_and_the_choice_is_remembered(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create();
        $this->actingAs($user);

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->callAction('cardWidth');

        $this->assertSame('full', $user->fresh()->getRawOriginal('order_card_width'));
        $html = $this->page($user->fresh(), $order);
        $this->assertStringContainsString('fi-width-full', $html);
        $this->assertStringContainsString('Вузько', $html);

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->callAction('cardWidth');

        $this->assertSame('narrow', $user->fresh()->getRawOriginal('order_card_width'));
        $this->assertStringNotContainsString('fi-width-full', $this->page($user->fresh(), $order));
    }

    public function test_the_width_belongs_to_one_user(): void
    {
        $order = $this->order();
        $mine = User::factory()->fullAccess()->create();
        $other = User::factory()->fullAccess()->create();

        $this->actingAs($mine);
        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->callAction('cardWidth');

        $this->assertStringContainsString('fi-width-full', $this->page($mine->fresh(), $order));
        $this->assertStringNotContainsString('fi-width-full', $this->page($other->fresh(), $order));
        $this->assertSame('narrow', $other->fresh()->getRawOriginal('order_card_width'));
    }

    public function test_the_value_is_a_named_column_and_not_a_bag(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'order_card_width'));
        foreach (['preferences', 'settings', 'ui_settings', 'options', 'meta'] as $bag) {
            $this->assertFalse(Schema::hasColumn('users', $bag), $bag);
        }
        $this->assertNotContains('order_card_width', (new User)->getFillable(), 'only the card\'s own switch writes it');
    }

    public function test_the_narrow_width_is_filaments_own_class_and_the_wide_one_is_the_panels(): void
    {
        $css = file_get_contents(public_path('css/filament/filament/app.css'));

        foreach ([OrderCardWidth::Narrow, OrderCardWidth::Full] as $width) {
            $this->assertStringContainsString('.fi-width-'.$width->contentWidth()->value, $css, 'the class exists in the panel stylesheet');
        }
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
        app(\App\Modules\Orders\Labels\OrderStatusLabels::class)->forget();
        app(\App\Modules\Rental\Models\CurrentShopSetting::class)->forget();
        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
        $n = count(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();

        $this->assertSame(5, $n);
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
        $this->assertStringContainsString("=== true", $html);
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
}
