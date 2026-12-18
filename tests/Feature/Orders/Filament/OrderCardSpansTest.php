<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\TestCase;

/**
 * docs/tasks/P-293-the-blocks-of-an-order-stand-side-by-side.md: the width of a block of the card, stored with the
 * order in `users.order_card_blocks` (`items:1,order,...`; since P-295 a word without a number is both columns).
 *
 * Border of the proof: these tests read the markup, the stored value and the published CSS. Where a block really
 * stands, that nothing spills out of it, and that the drag still moves it, is measured in a browser
 * (the report of P-293 has the numbers).
 */
class OrderCardSpansTest extends TestCase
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
        $client = Client::create(['name' => 'Ширина Клієнт', 'phone' => '+38 (050) 100-20-93', 'phone_key' => '501002093', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '4000', 'discount_amount' => '0', 'shipping_amount' => '0', 'legacy_id' => null,
        ]);
    }

    private function user(?string $stored = null): User
    {
        $user = User::factory()->fullAccess()->create();
        if ($stored !== null) {
            DB::table('users')->where('id', $user->id)->update(['order_card_blocks' => $stored]);
        }

        return $user->fresh();
    }

    private function page(User $user, Order $order): string
    {
        return $this->actingAs($user)->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    private function stored(User $user): string
    {
        return (string) DB::table('users')->where('id', $user->id)->value('order_card_blocks');
    }

    /** @return array<string, string> block => the data-card-span the markup carries */
    private function spansIn(string $html): array
    {
        preg_match_all('/<div data-card-block="([a-z]+)"([^>]*)>/', $html, $m, PREG_SET_ORDER);
        $spans = [];
        foreach ($m as $one) {
            $spans[$one[1]] = preg_match('/data-card-span="(\d)"/', $one[2], $s) ? $s[1] : '-';
        }

        return $spans;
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

    /** The press of the button as the browser sends it: the very call the button's `wire:click` names. */
    private function press(string $html, string $block, ?string $snapshot = null): array
    {
        $this->assertMatchesRegularExpression('/data-card-span-button="'.$block.'"[^>]*wire:click="mountAction\(\'cardSpan'.ucfirst($block).'\'/', $html, 'the button of the block carries the call');
        preg_match('/mountAction\(\'(cardSpan'.ucfirst($block).')\', \{\}, JSON\.parse\(\'([^\']*)\'\)\)/', html_entity_decode($html, ENT_QUOTES), $m);
        $context = json_decode(str_replace(chr(92).'u0022', '"', $m[2]), true);

        $component = $this->withHeaders(['X-Livewire' => 'true'])->postJson(
            app('livewire')->getUpdateUri(),
            ['components' => [['snapshot' => $snapshot ?? $this->snapshotOf($html), 'updates' => [], 'calls' => [['path' => '', 'method' => 'mountAction', 'params' => [$m[1], [], $context]]]]]],
        )->assertOk()->json('components.0');

        return ['snapshot' => $component['snapshot'], 'html' => $component['effects']['html'] ?? ''];
    }

    public function test_an_untouched_card_declares_both_columns_and_every_block_takes_the_whole_row(): void
    {
        $html = $this->page($this->user(), $this->order());

        $this->assertSame(['order' => '2', 'client' => '2', 'items' => '2', 'deposit' => '2', 'delivery' => '2', 'events' => '2'], $this->spansIn($html));
        $this->assertSame(1, substr_count($html, 'data-card-columns="2"'), 'P-295: the columns are declared whatever the blocks ask');
        $this->assertSame(1, substr_count($html, 'data-card-needs-wide'));
        $this->assertStringContainsString('--col-span-default: 1 / -1', $html, 'every block still takes the whole row of the grid');
    }

    public function test_the_value_stored_before_the_widths_draws_the_card_it_drew_before(): void
    {
        $order = $this->order();
        $plain = $this->page($this->user(), $order);
        $old = $this->page($this->user('events,delivery,deposit,items,client,order'), $order);

        $this->assertSame(['events', 'delivery', 'deposit', 'items', 'client', 'order'], array_keys($this->spansIn($old)));
        $this->assertSame(array_keys($this->spansIn($plain)), ['order', 'client', 'items', 'deposit', 'delivery', 'events']);
        $this->assertSame(['2'], array_values(array_unique($this->spansIn($old))), 'a plain word is the whole row, as it always was drawn');
    }

    public function test_a_spoiled_value_draws_the_default_look_and_hides_no_block(): void
    {
        $order = $this->order();

        foreach (['items:9', 'items:x,order:0', 'items:2:2', ':::', 'nonsense', 'items:-2'] as $stored) {
            $html = $this->page($this->user($stored), $order);

            $this->assertCount(6, $this->spansIn($html), $stored);
            $this->assertSame(['2'], array_values(array_unique($this->spansIn($html))), $stored);
        }
    }

    public function test_a_narrowed_block_says_so_where_the_css_reads_it(): void
    {
        $html = $this->page($this->user('items:1,order,client:1,deposit,delivery,events'), $this->order());

        $this->assertSame(['items' => '1', 'order' => '2', 'client' => '1', 'deposit' => '2', 'delivery' => '2', 'events' => '2'], $this->spansIn($html));
        $this->assertSame(1, substr_count($html, 'data-card-columns="2"'));
        $this->assertSame(1, substr_count($html, 'data-card-needs-wide'), 'only the block of the items');
        $this->assertMatchesRegularExpression('/data-card-block="items"[^>]*data-card-needs-wide/', $html);
    }

    public function test_every_block_has_a_button_that_names_what_it_will_do(): void
    {
        $html = $this->page($this->user('items:1'), $this->order());

        foreach (['order', 'client', 'items', 'deposit', 'delivery', 'events'] as $block) {
            $this->assertSame(1, substr_count($html, 'data-card-span-button="'.$block.'"'), $block);
        }
        $this->assertMatchesRegularExpression('/title="Розтягнути блок «Позиції» на всю ширину'.preg_quote(e(OrderCardPresenter::WIDE_BLOCK_HINT), '/').'"[^>]*data-card-span-button="items"/', $html, 'a narrowed block offers to widen');
        $this->assertMatchesRegularExpression('/title="Звузити блок «Замовлення» до половини ширини"[^>]*data-card-span-button="order"/', $html, 'a block on the whole row offers to narrow');
    }

    /**
     * docs/tasks/P-297: the strip 1400-1809 px forces the items block wide whatever is stored, so its width button
     * there would offer what is already so. The server cannot know the strip, so it sends the button AND the note,
     * and the container query shows one. Widths in pixels are measured in a browser (the report of P-297).
     */
    public function test_the_items_block_carries_a_note_beside_its_button_and_no_other_block_does(): void
    {
        foreach ([null, 'items:1,order,client,deposit,delivery,events'] as $stored) {
            $html = $this->page($this->user($stored), $this->order());

            $this->assertSame(1, substr_count($html, 'data-card-span-note'), 'one note on the page');
            $this->assertMatchesRegularExpression('/data-card-span-note="items"/', $html);
            $this->assertSame(1, substr_count($html, 'data-card-span-button="items"'), 'the button stays');
            $this->assertStringContainsString(e(OrderCardPresenter::FORCED_WIDE_NOTE), $html, 'the words come from PHP');
            $this->assertSame(1, substr_count($html, 'data-card-needs-wide'), 'the note does not add a second mark');
        }
    }

    public function test_the_note_is_out_of_sight_by_default_and_replaces_the_button_only_in_the_strip(): void
    {
        $css = file_get_contents(resource_path('css/filament/orders/order-card.css'));

        $this->assertMatchesRegularExpression('/\.adm-ord-card\[data-card-columns\] \[data-card-span-note\]\s*\{\s*display:\s*none;/', $css, 'hidden outside the strip');
        $this->assertSame(1, preg_match('/@container adm-card \(min-width: 1400px\) and \(max-width: 1809px\) \{\s*\.adm-ord-card\[data-card-columns="2"\] \[data-card-span-button="items"\]\s*\{\s*display:\s*none;\s*\}\s*\.adm-ord-card\[data-card-columns="2"\] \[data-card-span-note\]\s*\{\s*display:\s*inline-flex;/', $css), 'the same strip as the forced width swaps the two');
        $this->assertStringNotContainsString('!important', $css);
        $this->assertDoesNotMatchRegularExpression('/content:\s*[\'"]Ширину/u', $css, 'no words in the CSS');
    }

    public function test_the_press_goes_round_and_is_stored_in_the_same_value_as_the_order(): void
    {
        $order = $this->order();
        $user = $this->user('client,order,items,deposit,delivery,events');
        $page = $this->page($user, $order);

        $first = $this->press($page, 'items');
        $this->assertSame('client,order,items:1,deposit,delivery,events', $this->stored($user), 'the order stays, the width is added to the word');
        $this->assertSame(['client' => '2', 'order' => '2', 'items' => '1'], array_slice($this->spansIn($first['html']), 0, 3), 'only the pressed block changed');
        $this->assertStringContainsString('Розтягнути блок «Позиції» на всю ширину', $first['html'], 'the label turned over');
        $this->assertStringNotContainsString('Звузити блок «Позиції»', $first['html']);

        $second = $this->press($first['html'], 'items', $first['snapshot']);
        $this->assertSame('client,order,items,deposit,delivery,events', $this->stored($user), 'back to a plain word');
        $this->assertSame('2', $this->spansIn($second['html'])['items']);
        $this->assertStringContainsString('Звузити блок «Позиції» до половини ширини', $second['html']);
    }

    public function test_the_widths_are_still_there_after_a_reload_and_on_another_order(): void
    {
        $user = $this->user();
        $this->press($this->page($user, $this->order()), 'events');

        $this->assertSame('order,client,items,deposit,delivery,events:1', $this->stored($user));
        $other = $this->order();
        $this->assertSame('1', $this->spansIn($this->page($user->fresh(), $other))['events']);
    }

    public function test_a_press_of_one_user_does_not_move_the_card_of_another(): void
    {
        $order = $this->order();
        $mine = $this->user();
        $other = $this->user();

        $this->press($this->page($mine, $order), 'order');

        $this->assertSame('order:1,client,items,deposit,delivery,events', $this->stored($mine));
        $this->assertSame('order,client,items,deposit,delivery,events', $this->stored($other));
        $this->assertSame('2', $this->spansIn($this->page($other, $order))['order']);
    }

    public function test_a_drop_moves_blocks_and_keeps_their_widths(): void
    {
        $order = $this->order();
        $user = $this->user('order,client:1,items,deposit,delivery:1,events');
        $this->actingAs($user);

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
            ->call('reorderCardBlocks', ['delivery', 'items', 'client', 'order', 'events', 'deposit'])
            ->assertReturned(true);

        $this->assertSame('delivery:1,items,client:1,order,events,deposit', $this->stored($user));
    }

    public function test_a_drop_still_refuses_what_is_not_the_six_blocks_and_leaves_the_widths(): void
    {
        $order = $this->order();
        $user = $this->user('order,client:1,items,deposit,delivery,events');
        $this->actingAs($user);

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
            ->call('reorderCardBlocks', ['client:1', 'order', 'items', 'deposit', 'delivery', 'events'])
            ->assertReturned(false)
            ->assertNotified('Порядок не збережено');

        $this->assertSame('order,client:1,items,deposit,delivery,events', $this->stored($user), 'a width is not a key the screen may send');
    }

    public function test_the_reset_button_brings_back_the_plain_order_and_the_single_column(): void
    {
        $order = $this->order();
        $user = $this->user('events:1,delivery,deposit,items:1,client,order');
        $this->actingAs($user);

        Livewire::test(ViewOrder::class, ['record' => $order->getKey()])->callAction('resetCardBlocks');

        $this->assertSame('order,client,items,deposit,delivery,events', $this->stored($user));
        $this->assertSame(['2'], array_values(array_unique($this->spansIn($this->page($user->fresh(), $order)))));
    }

    /** The reset is a button of the header, pressed as the browser presses it: the answer carries the card as it now is. */
    public function test_the_answer_to_the_reset_already_draws_the_single_column(): void
    {
        $order = $this->order();
        $user = $this->user('events:1,delivery,deposit,items:1,client,order');
        $page = $this->page($user, $order);
        $this->assertSame('1', $this->spansIn($page)['events']);

        $component = $this->withHeaders(['X-Livewire' => 'true'])->postJson(
            app('livewire')->getUpdateUri(),
            ['components' => [['snapshot' => $this->snapshotOf($page), 'updates' => [], 'calls' => [['path' => '', 'method' => 'mountAction', 'params' => ['resetCardBlocks', [], []]]]]]],
        )->assertOk()->json('components.0');

        $this->assertSame('order,client,items,deposit,delivery,events', $this->stored($user));
        $this->assertSame(['2'], array_values(array_unique($this->spansIn($component['effects']['html']))));
        $this->assertSame(['order', 'client', 'items', 'deposit', 'delivery', 'events'], array_keys($this->spansIn($component['effects']['html'])));
    }

    public function test_a_block_that_is_not_on_the_card_is_refused_out_loud_and_nothing_is_written(): void
    {
        $order = $this->order();
        $user = $this->user('items:1,order,client,deposit,delivery,events');
        $this->actingAs($user);

        foreach (['nonsense', '', 'items:1', 'ITEMS'] as $block) {
            Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
                ->call('cycleCardBlockSpan', $block)
                ->assertReturned(false)
                ->assertNotified('Ширину не збережено');
        }

        $this->assertSame('items:1,order,client,deposit,delivery,events', $this->stored($user));
    }

    public function test_a_press_that_could_not_be_written_stores_nothing_and_says_so(): void
    {
        $order = $this->order();
        $user = $this->user();
        $this->actingAs($user);
        User::saving(function (): void {
            throw new \RuntimeException('the write failed');
        });

        try {
            Livewire::test(ViewOrder::class, ['record' => $order->getKey()])
                ->call('cycleCardBlockSpan', 'items')
                ->assertReturned(false)
                ->assertNotified('Порядок не збережено');
        } finally {
            User::flushEventListeners();
            User::clearBootedModels();
        }

        $this->assertSame('order,client,items,deposit,delivery,events', $this->stored($user));
    }

    /**
     * The rules of P-293 in the published CSS. That they hold on a real card is measured in a browser; here
     * only what a build can lose: every rule hangs on `data-card-columns` (so an untouched card matches none),
     * the grid is two columns from 1400 px, and the items block takes both until a column of it is as wide as
     * its own table needs (the table's 845 px + 2 x 24 px of the block's padding = 893 a column; 2 x 893 + the 24 px gap = 1810 px).
     */
    public function test_the_css_matches_nothing_on_a_card_nobody_widened_and_guards_the_items_table(): void
    {
        $css = file_get_contents(public_path('css/app/orders-order-card.css'));
        $this->assertSame(md5_file(resource_path('css/filament/orders/order-card.css')), md5_file(public_path('css/app/orders-order-card.css')), 'published copy is current (M-19)');

        $start = strpos($css, 'P-293-the-blocks-of-an-order-stand-side-by-side');
        $this->assertNotFalse($start);
        $end = strpos($css, 'P-173-item-name-links-to-product');
        $block = substr($css, $start, $end - $start);
        preg_match_all('/^\s*(\.adm-ord-card[^{]*)\{/m', $block, $selectors);
        $this->assertNotEmpty($selectors[1]);
        foreach ($selectors[1] as $selector) {
            $this->assertStringContainsString('[data-card-columns', $selector, 'a rule of P-293 that does not wait for the mark');
        }

        $this->assertStringContainsString('@container adm-card (min-width: 1400px) {', $block);
        // P-296: a flow of two columns, not a grid of two (a grid row has one height: 350 px of empty room on order 2040).
        $this->assertStringContainsString('column-count: 2;', $block);
        $this->assertStringNotContainsString('grid-template-columns', $block);
        $this->assertMatchesRegularExpression('/\.fi-grid-col\s*\{\s*break-inside:\s*avoid;/', $block, 'a block is never cut between columns');
        $this->assertMatchesRegularExpression('/:has\(\[data-card-span="2"\]\)\s*\{\s*column-span:\s*all;/', $block);
        $this->assertStringContainsString('@container adm-card (min-width: 1400px) and (max-width: 1809px) {', $block);
        $this->assertMatchesRegularExpression('/:has\(\[data-card-needs-wide\]\)\s*\{\s*column-span:\s*all;/', $block);
        $this->assertSame(1810, 2 * (845 + 2 * 24) + 24);
    }
}
