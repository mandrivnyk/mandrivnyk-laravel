<?php

namespace Tests\Feature\Orders\Filament;

use App\Enums\OrderItemColumn;
use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * docs/tasks/P-283-the-columns-of-the-lines-keep-the-order-someone-chose.md: the eight movable columns of the
 * "Позиції" block stand in the order the user chose, `users.order_item_columns`. The head, the rows and the closing
 * row are drawn from one list; the thumbnail never moves; the tone of the term (P-267) is on the term's cell.
 * Everything that reads the page goes over real HTTP. Not provable here: that a drag with a mouse works (SortableJS
 * is the browser's); what is proven is the markup that arms it and the server that answers its drop.
 */
class OrderItemColumnsOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    private const DEFAULT = ['Назва', 'К-сть', 'Ціна', 'Сума', 'Строк', 'Вихідні', '30%', 'Застава'];

    private function order(): Order
    {
        static $n = 0;
        $n++;
        $client = Client::create(['name' => "Стовпці Клієнт {$n}", 'phone' => sprintf('+38067%07d', $n), 'phone_key' => sprintf('67%07d', $n), 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '3500', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function rental(Order $order, ?string $from, string $name = 'Намет Denali'): OrderItem
    {
        $location = Location::firstOrCreate(['code' => 'col-loc'], ['name' => 'Тест', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $booking = $from === null ? null : RentalBooking::create([
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id, 'order_id' => $order->id, 'catalogue_product_id' => null,
            'quantity' => 1, 'date_from' => $from, 'date_to' => date('Y-m-d', strtotime($from.' +3 days')), 'billed_days' => 2, 'is_weekend' => true,
            'unit_price' => 875, 'total_price' => 1750, 'deposit_amount' => '3800', 'status' => BookingStatus::Returned, 'channel' => 'site',
        ]);

        return OrderItem::create([
            'order_id' => $order->id, 'rental_booking_id' => $booking?->id, 'kind' => OrderItemKind::Rental,
            'name_snapshot' => $name, 'unit_price' => 875, 'quantity' => 1, 'total_price' => 1750,
        ]);
    }

    private function sale(Order $order): OrderItem
    {
        return OrderItem::create([
            'order_id' => $order->id, 'rental_booking_id' => null, 'kind' => OrderItemKind::Sale,
            'name_snapshot' => 'Каремат', 'unit_price' => 300, 'quantity' => 2, 'total_price' => 600,
        ]);
    }

    private function user(?string $stored = null): User
    {
        $user = User::factory()->fullAccess()->create();
        if ($stored !== null) {
            $user->forceFill(['order_item_columns' => $stored])->save();
        }

        return $user;
    }

    private function page(User $user, Order $order): string
    {
        return $this->actingAs($user)->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    /** @return list<string> the words of the head of one group's table, the thumbnail's empty head left out */
    private function heads(string $html, string $group = 'rental'): array
    {
        $out = [];
        foreach ($this->xpath($html)->query('//div[@data-group="'.$group.'"]//thead/tr/th[position() > 2]') as $th) {
            $out[] = trim(preg_replace('/\s+/u', ' ', str_replace("\u{2807}", '', $th->textContent)));
        }

        return $out;
    }

    /** @return list<string> the data-column keys of the head */
    private function headKeys(string $html, string $group = 'rental'): array
    {
        $out = [];
        $byTitle = [];
        foreach (OrderItemColumn::cases() as $c) {
            $byTitle[$c->title()] = $c->value;
        }
        foreach ($this->heads($html, $group) as $title) {
            $out[] = $byTitle[$title];
        }

        return $out;
    }

    /** @return list<DOMElement> the cells of one body row (1-based) */
    private function row(string $html, int $n = 1, string $group = 'rental'): array
    {
        return iterator_to_array($this->xpath($html)->query('//div[@data-group="'.$group.'"]//tbody/tr['.$n.']/td'), false);
    }

    /** @return list<DOMElement> */
    private function foot(string $html): array
    {
        return iterator_to_array($this->xpath($html)->query('//div[@data-group="rental"]//tfoot/tr/td'), false);
    }

    private function text(DOMElement $cell): string
    {
        return trim(preg_replace('/\s+/u', ' ', $cell->textContent));
    }

    private function twoLines(): Order
    {
        $order = $this->order();
        $this->rental($order, '2020-03-06', 'Намет Denali');
        $this->rental($order, '2020-03-10', 'Рюкзак Osprey');

        return $order;
    }

    public function test_by_default_the_columns_stand_as_they_stood_before(): void
    {
        $html = $this->page($this->user(), $this->twoLines());

        $this->assertSame(self::DEFAULT, $this->heads($html));
        $this->assertCount(10, $this->row($html), 'the row number (P-292), the thumbnail and eight columns');
        $this->assertCount(10, $this->foot($html));
        $this->assertSame('06.03 — 09.03.2020 (2 дні)', $this->text($this->row($html)[6]));
    }

    public function test_the_head_the_rows_and_the_closing_row_follow_the_same_list(): void
    {
        $html = $this->page($this->user('deposit,term,name,sum,price,quantity,weekend,prepay'), $this->twoLines());

        $this->assertSame(['Застава', 'Строк', 'Назва', 'Сума', 'Ціна', 'К-сть', 'Вихідні', '30%'], $this->heads($html));

        $row = $this->row($html, 1);
        $this->assertSame('3 800 грн', $this->text($row[2]));
        $this->assertSame('06.03 — 09.03.2020 (2 дні)', $this->text($row[3]));
        $this->assertStringContainsString('Намет Denali', $this->text($row[4]));
        $this->assertSame('так', $this->text($row[8]));

        // The closing row: the same places, the total of each column under its own head.
        $foot = $this->foot($html);
        $this->assertCount(10, $foot);
        $this->assertSame('', $this->text($foot[0]), 'the closing row counts nothing, so the number cell is empty (P-292)');
        $this->assertSame('', $this->text($foot[1]));
        $this->assertSame(['deposit', 'days', null, 'sum', 'price', 'quantity', 'weekend', 'prepay'], array_map(fn (DOMElement $c) => $c->getAttribute('data-total') ?: null, array_slice($foot, 2)));
        $this->assertSame('Разом', $this->text($foot[4]));
        $this->assertSame('2', $this->text($foot[7]), 'the quantity total sits under К-сть');
    }

    public function test_the_thumbnail_does_not_move_and_has_no_grip(): void
    {
        $order = $this->twoLines();
        $html = $this->page($this->user('prepay,deposit,weekend,term,sum,price,quantity,name'), $order);

        $this->assertSame('1', $this->text($this->row($html)[0]), 'the row number stands first (P-292) and is not movable either');
        $this->assertSame('', $this->text($this->row($html)[1]));
        $this->assertSame('', $this->text($this->foot($html)[1]));
        $this->assertSame(['prepay', 'deposit', 'weekend', 'term', 'sum', 'price', 'quantity', 'name'], $this->headKeys($html), 'eight movable heads after the thumbnail');
        $thumb = $this->xpath($html)->query('//div[@data-group="rental"]//thead/tr/th[2]')->item(0);
        $this->assertSame('fi-orders-thumb-head', $thumb->getAttribute('class'));
        $this->assertSame('', trim($thumb->textContent));
        $this->assertStringContainsString('fi-orders-thumb', $this->xpath($html)->query('//div[@data-group="rental"]//tbody/tr[1]/td[2]')->item(0)->getAttribute('class'));

        $this->assertNull(OrderItemColumn::tryFrom('thumb'));
        $this->assertNull(OrderItemColumn::strict(['thumb', 'name', 'quantity', 'price', 'sum', 'term', 'weekend', 'prepay', 'deposit']), 'a ninth word is refused');
        $this->assertCount(8, OrderItemColumn::cases());
    }

    public function test_a_head_is_dragged_by_its_grip_only(): void
    {
        $html = $this->page($this->user(), $this->twoLines());
        $xp = $this->xpath($html);

        $this->assertSame(1, $xp->query('//div[@data-group="rental"]//tr[@data-items-column-head]')->length);
        $arm = $xp->query('//tr[@data-items-column-head]')->item(0)->getAttribute('x-init');
        $this->assertStringContainsString("draggable: 'th:not(.fi-orders-thumb-head):not(.adm-ord-numhead)'", $arm, 'neither the thumbnail head nor the number head is draggable (P-292)');
        $this->assertStringContainsString("handle: '.adm-ord-colgrip'", $arm, 'the drag is taken by the grip element, as the blocks do');
        $this->assertStringNotContainsString('filter:', $arm, 'no strip of a number of pixels beside the sign');
        $this->assertDoesNotMatchRegularExpression('/\b28\b/', $arm);
        $this->assertStringContainsString('reorderItemColumns', $arm);
        $this->assertSame('name,quantity,price,sum,term,weekend,prepay,deposit', $xp->query('//tr[@data-items-column-head]')->item(0)->getAttribute('data-group-columns'));
        $css = file_get_contents(resource_path('css/filament/orders/order-card.css'));
        $this->assertMatchesRegularExpression('/\.adm-ord-colgrip::before\s*\{\s*content: "\\\\2807"/', $css, 'the sign is drawn inside the grip element');
        $grips = $xp->query('//div[@data-group="rental"]//thead/tr/th/span[@class="adm-ord-colgrip"]');
        $this->assertSame(8, $grips->length, 'one grip in each of the eight movable heads');
        $this->assertSame('', $grips->item(0)->textContent, 'the grip carries no text');
        $this->assertSame('true', $grips->item(0)->getAttribute('aria-hidden'));
        $this->assertSame(0, $xp->query('//div[@data-group="rental"]//thead/tr/th[2]//span')->length, 'the thumbnail head has no grip');
        // The nested drag of the blocks keeps its own grip.
        $this->assertStringContainsString("handle: '.adm-ord-grip'", $html);
    }

    public function test_the_tone_of_the_term_travels_with_its_cell(): void
    {
        $user = $this->user('deposit,weekend,term,name,quantity,price,sum,prepay');
        $order = $this->twoLines();
        $html = $this->page($user, $order);

        foreach ([1, 2] as $n) {
            $row = $this->row($html, $n);
            $this->assertSame('adm-ord-dates adm-ord-dates--'.$n, $row[4]->getAttribute('class'), 'the tone is on the cell where the term stands');
            foreach ([2, 3, 5, 6, 7, 8, 9] as $i) {
                $this->assertStringNotContainsString('adm-ord-dates', $row[$i]->getAttribute('class'));
            }
        }
    }

    public function test_a_line_without_booking_says_so_once_for_each_run_of_booking_columns(): void
    {
        $order = $this->order();
        $this->rental($order, null);
        // Default order: one run of four after the money columns, as before.
        $html = $this->page($this->user(), $order);
        $row = $this->row($html);
        $this->assertCount(7, $row);
        $this->assertSame('4', $row[6]->getAttribute('colspan'));

        // Split: term and weekend at the front, prepay in the middle, deposit last: three runs.
        $html = $this->page($this->user('term,weekend,name,quantity,prepay,price,sum,deposit'), $order);
        $row = $this->row($html);
        $this->assertSame('2', $row[2]->getAttribute('colspan'));
        $this->assertSame('1', $row[5]->getAttribute('colspan'));
        $this->assertSame('1', $row[8]->getAttribute('colspan'));
        $this->assertCount(9, $row);
        $this->assertSame(3, substr_count($html, 'бронювання немає'));
    }

    public function test_the_sale_group_takes_the_same_order_of_the_columns_it_has(): void
    {
        $order = $this->twoLines();
        $this->sale($order);
        $html = $this->page($this->user('deposit,sum,term,name,prepay,quantity,weekend,price'), $order);

        $this->assertSame(['sum', 'name', 'quantity', 'price'], $this->headKeys($html, 'sale'));
        $row = $this->row($html, 1, 'sale');
        $this->assertCount(6, $row);
        $this->assertSame('600 грн', $this->text($row[2]));
        $this->assertStringStartsWith('Каремат', $this->text($row[3]));
        $this->assertSame('2', $this->text($row[4]));
        $this->assertSame('300 грн', $this->text($row[5]));
    }

    public function test_the_order_is_each_users_own(): void
    {
        $order = $this->twoLines();
        $a = $this->user();
        $b = $this->user();

        Livewire::actingAs($a)->test(ViewOrder::class, ['record' => $order->getKey()])
            ->call('reorderItemColumns', ['sum', 'name', 'quantity', 'price', 'term', 'weekend', 'prepay', 'deposit'])->assertOk();

        $this->assertSame('sum,name,quantity,price,term,weekend,prepay,deposit', $a->fresh()->order_item_columns);
        $this->assertSame(OrderItemColumn::defaultString(), $b->fresh()->order_item_columns, 'the other user is untouched');

        $this->assertSame(['Сума', 'Назва', 'К-сть', 'Ціна', 'Строк', 'Вихідні', '30%', 'Застава'], $this->heads($this->page($a->fresh(), $order)));
        $this->assertSame(self::DEFAULT, $this->heads($this->page($b->fresh(), $order)));

        $b->forceFill(['order_item_columns' => 'deposit,prepay,weekend,term,sum,price,quantity,name'])->save();
        $this->assertSame(['Застава', '30%', 'Вихідні', 'Строк', 'Сума', 'Ціна', 'К-сть', 'Назва'], $this->heads($this->page($b->fresh(), $order)));
        $this->assertSame(['Сума', 'Назва', 'К-сть', 'Ціна', 'Строк', 'Вихідні', '30%', 'Застава'], $this->heads($this->page($a->fresh(), $order)), 'and the first is still its own');
    }

    /** The drop as the browser sends it: one POST to Livewire's update endpoint, then a fresh page. */
    public function test_a_drop_is_kept_after_the_page_is_loaded_again_and_on_another_order(): void
    {
        $order = $this->twoLines();
        $other = $this->twoLines();
        $user = $this->user();
        $html = $this->page($user, $order);
        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m);
        $snapshot = null;
        foreach ($m[1] as $raw) {
            $candidate = html_entity_decode($raw, ENT_QUOTES);
            if (str_ends_with(json_decode($candidate, true)['memo']['name'], 'ViewOrder')) {
                $snapshot = $candidate;
            }
        }
        $this->assertNotNull($snapshot);

        $response = $this->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot, 'updates' => [],
            'calls' => [['path' => '', 'method' => 'reorderItemColumns', 'params' => [['term', 'name', 'quantity', 'price', 'sum', 'weekend', 'prepay', 'deposit']]]],
        ]]])->assertOk();
        $this->assertTrue($response->json('components.0.effects.returns.0'), 'the browser is told it is stored');

        $this->assertSame(['Строк', 'Назва', 'К-сть', 'Ціна', 'Сума', 'Вихідні', '30%', 'Застава'], $this->heads($this->page($user->fresh(), $order)), 'after the reload');
        $this->assertSame(['Строк', 'Назва', 'К-сть', 'Ціна', 'Сума', 'Вихідні', '30%', 'Застава'], $this->heads($this->page($user->fresh(), $other)), 'on another order');
    }

    public function test_a_refused_drop_stores_nothing_and_says_so(): void
    {
        $user = $this->user('sum,name,quantity,price,term,weekend,prepay,deposit');
        $order = $this->twoLines();

        foreach ([
            ['name', 'quantity', 'price', 'sum', 'term', 'weekend', 'prepay'],
            ['name', 'name', 'price', 'sum', 'term', 'weekend', 'prepay', 'deposit'],
            ['name', 'quantity', 'price', 'sum', 'term', 'weekend', 'prepay', 'colour'],
        ] as $bad) {
            Livewire::actingAs($user)->test(ViewOrder::class, ['record' => $order->getKey()])->call('reorderItemColumns', $bad)->assertNotified('Порядок не збережено');
            $this->assertSame('sum,name,quantity,price,term,weekend,prepay,deposit', $user->fresh()->order_item_columns);
        }
    }

    /** @return array<string, array{string}> */
    public static function garbage(): array
    {
        return [
            'an unknown word' => ['deposit,prepay,weekend,term,sum,price,quantity,name,colour'],
            'a repeat' => ['name,name,price,sum,term,weekend,prepay,deposit'],
            'a gap' => ['deposit,prepay,weekend,term,sum,price'],
            'an empty string' => [''],
        ];
    }

    #[DataProvider('garbage')]
    public function test_stored_garbage_is_thrown_away_and_the_default_order_is_drawn(string $stored): void
    {
        $user = $this->user($stored);

        $this->assertSame(OrderItemColumn::defaultOrder(), $user->fresh()->orderItemColumns());
        $this->assertSame(self::DEFAULT, $this->heads($this->page($user->fresh(), $this->twoLines())));
    }

    public function test_the_button_gives_the_default_order_back(): void
    {
        $user = $this->user('deposit,prepay,weekend,term,sum,price,quantity,name');
        $order = $this->twoLines();

        $html = $this->page($user, $order);
        $this->assertStringContainsString('Типовий порядок стовпців', $html);
        $this->assertSame('Застава', $this->heads($html)[0]);

        Livewire::actingAs($user)->test(ViewOrder::class, ['record' => $order->getKey()])->callAction('resetItemColumns')->assertHasNoActionErrors();

        $this->assertSame(OrderItemColumn::defaultString(), $user->fresh()->order_item_columns);
        $this->assertSame(self::DEFAULT, $this->heads($this->page($user->fresh(), $order)));
    }

    public function test_the_blocks_button_and_the_columns_button_do_not_touch_each_others_value(): void
    {
        $user = $this->user('deposit,prepay,weekend,term,sum,price,quantity,name');
        $user->forceFill(['order_card_blocks' => 'events,order,client,items,deposit,delivery'])->save();
        $order = $this->twoLines();

        Livewire::actingAs($user)->test(ViewOrder::class, ['record' => $order->getKey()])->callAction('resetCardBlocks');
        $this->assertSame('deposit,prepay,weekend,term,sum,price,quantity,name', $user->fresh()->order_item_columns);

        Livewire::actingAs($user)->test(ViewOrder::class, ['record' => $order->getKey()])->callAction('resetItemColumns');
        $this->assertSame('order,client,items,deposit,delivery,events', $user->fresh()->order_card_blocks);
    }

    public function test_the_list_screen_shows_the_order_but_has_no_grips(): void
    {
        $order = $this->twoLines();
        $user = $this->user('deposit,prepay,weekend,term,sum,price,quantity,name');

        $html = Livewire::actingAs($user)->test(ListOrders::class)->call('selectOrder', $order->getKey())->html();

        $this->assertMatchesRegularExpression('/fi-orders-thumb-head"><\/th>\s*(<!--.*?-->)?\s*<th>Застава<\/th>\s*<th class="fi-orders-num">30%<\/th>/s', $html);
        $this->assertStringNotContainsString('data-items-column-head', $html);
    }
}
