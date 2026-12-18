<?php

namespace Tests\Feature\Orders\Filament;

use App\Enums\OrderCardWidth;
use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter as P;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
use App\Modules\Orders\Labels\OrderStatusLabels;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\CatalogueProducts\CatalogueProductResource;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueImage;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\CurrentShopSetting;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Filament\Support\Enums\Width;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-60-orders-admin.md: read-only list and card of migrated
 * orders. The card is requested over real HTTP: the panel only sees a
 * resource if the provider discovers it, which Livewire::test() would not
 * notice.
 */
class OrderResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));
    }

    private function client(string $name = 'Іван Петренко', string $phone = '+38 (067) 123-45-67'): Client
    {
        return Client::create([
            'name' => $name,
            'phone' => $phone,
            'phone_key' => substr(preg_replace('/\D+/', '', $phone), -9),
            'source_site' => 'prokat',
        ]);
    }

    private function order(?Client $client = null, array $overrides = []): Order
    {
        static $n = 0;
        $n++;

        $createdAt = $overrides['created_at'] ?? null;
        unset($overrides['created_at']);

        $order = Order::create(array_merge([
            'site' => 'prokat',
            'customer_id' => ($client ?? $this->client("Клієнт {$n}", sprintf('+38050%07d', $n)))->id,
            'status' => OrderStatus::Returned,
            'channel' => OrderChannel::Site,
            'currency' => 'UAH',
            'total_amount' => 1750,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'legacy_id' => 1000 + $n,
            'number' => 1000 + $n,
        ], $overrides));

        if ($createdAt !== null) {
            $order->forceFill(['created_at' => $createdAt])->saveQuietly();
        }

        return $order;
    }

    private function product(): CatalogueProduct
    {
        static $n = 0;
        $n++;
        $category = CatalogueCategory::create(['sort' => $n, 'is_active' => true]);

        return CatalogueProduct::create([
            'catalogue_category_id' => $category->id,
            'slug' => "order-product-{$n}",
            'is_rentable' => true,
            'servicing_days' => 1,
        ]);
    }

    /** A rental line with its booking; `$product = null` is a line whose product is gone. */
    private function rentalItem(Order $order, ?CatalogueProduct $product, ?string $deposit, string $name = 'Намет Denali'): OrderItem
    {
        $location = Location::firstOrCreate(['code' => 'ord-loc'], ['name' => 'Тест', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);

        $booking = RentalBooking::create([
            'pickup_location_id' => $location->id,
            'return_location_id' => $location->id,
            'order_id' => $order->id,
            'catalogue_product_id' => $product?->id,
            'quantity' => 1,
            'date_from' => '2020-03-06',
            'date_to' => '2020-03-09',
            'billed_days' => 2,
            'is_weekend' => true,
            'unit_price' => 875,
            'total_price' => 1750,
            'deposit_amount' => $deposit,
            'status' => BookingStatus::Returned,
            'channel' => 'site',
        ]);

        return OrderItem::create([
            'order_id' => $order->id,
            'catalogue_product_id' => $product?->id,
            'rental_booking_id' => $booking->id,
            'kind' => OrderItemKind::Rental,
            'name_snapshot' => $name,
            'unit_price' => 875,
            'quantity' => 1,
            'total_price' => 1750,
        ]);
    }

    private function saleItem(Order $order, string $name = 'Шапка Kama'): OrderItem
    {
        return OrderItem::create([
            'order_id' => $order->id,
            'kind' => OrderItemKind::Sale,
            'name_snapshot' => $name,
            'unit_price' => 803,
            'quantity' => 1,
            'total_price' => 803,
        ]);
    }

    private function event(Order $order, ?int $actorId = null): OrderEvent
    {
        return OrderEvent::create([
            'order_id' => $order->id,
            'type' => 'create',
            'actor_id' => $actorId,
            'from_status' => null,
            'to_status' => OrderStatus::Returned,
            'occurred_at' => '2018-12-22 10:07:48',
            'note' => null,
        ]);
    }

    /** The text a person reads: tags off, a space where a label meets its value. */
    private function readable(string $html): string
    {
        return preg_replace('/\s+/u', ' ', strip_tags(str_replace('</dt>', '</dt> ', $html)));
    }

    private function card(Order $order): string
    {
        $response = $this->actingAs(User::factory()->fullAccess()->create())
            ->get(OrderResource::getUrl('view', ['record' => $order]));
        $response->assertOk();

        return $response->getContent();
    }

    /** The text of every element with the given class, tags stripped. */
    private function cells(string $html, string $class): array
    {
        preg_match_all('/<td class="'.$class.'">(.*?)<\/td>/s', $html, $m);

        return array_map(fn ($cell) => trim(preg_replace('/\s+/', ' ', strip_tags($cell))), $m[1]);
    }

    public function test_the_list_opens_over_http_and_shows_the_columns(): void
    {
        $order = $this->order($this->client('Марія Коваль', '+38 (050) 777-00-11'), ['total_amount' => 2500]);
        $this->saleItem($order);
        $this->saleItem($order);

        $response = $this->actingAs(User::factory()->fullAccess()->create())->get(OrderResource::getUrl('index'));

        $response->assertOk();
        $response->assertSee('Марія Коваль');
        // P-241: the phone is hidden until switched on (OrdersListWidthTest).
        $response->assertDontSee('050 777-00-11');
        $response->assertDontSee('+38 (050)');
        $response->assertSee('2 500 грн');
        $response->assertSee('Здано');
        $response->assertSee((string) $order->number);
    }

    public function test_the_panel_menu_links_to_orders(): void
    {
        $response = $this->actingAs(User::factory()->fullAccess()->create())->get(OrderResource::getUrl('index'));

        $response->assertSee('Замовлення');
    }

    public function test_search_finds_by_phone_in_any_notation_and_by_name(): void
    {
        $target = $this->order($this->client('Олена Шевчук', '+38 (067) 123-45-67'));
        $other = $this->order($this->client('Петро Іванов', '+38 (093) 999-88-77'));

        $this->actingAs(User::factory()->fullAccess()->create());

        foreach (['0671234567', '067 123', '+38 (067) 123-45-67', '671234567'] as $term) {
            Livewire::test(ListOrders::class)
                ->searchTable($term)
                ->assertCanSeeTableRecords([$target])
                ->assertCanNotSeeTableRecords([$other]);
        }

        Livewire::test(ListOrders::class)
            ->searchTable('Шевчук')
            ->assertCanSeeTableRecords([$target])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_search_finds_a_differently_written_phone_and_names_in_any_order(): void
    {
        // P-66: stored "0671234567", searched in every other notation.
        $target = $this->order($this->client('Олена Шевчук', '0671234567'));
        $other = $this->order($this->client('Петро Іванов', '0939998877'));

        $this->actingAs(User::factory()->fullAccess()->create());

        foreach (['+38 (067) 123-45-67', '0671234567', '067 123 45 67', '671234567'] as $term) {
            Livewire::test(ListOrders::class)
                ->searchTable($term)
                ->assertCanSeeTableRecords([$target])
                ->assertCanNotSeeTableRecords([$other]);
        }

        foreach (['Шевчук Олена', 'Олена Шевчук', 'шевчук'] as $term) {
            Livewire::test(ListOrders::class)
                ->searchTable($term)
                ->assertCanSeeTableRecords([$target])
                ->assertCanNotSeeTableRecords([$other]);
        }

        // And the other way round: stored in the international form.
        $intl = $this->order($this->client('Марія Коваль', '+38 (050) 777-00-11'));
        Livewire::test(ListOrders::class)
            ->searchTable('0507770011')
            ->assertCanSeeTableRecords([$intl])
            ->assertCanNotSeeTableRecords([$target, $other]);
    }

    public function test_the_list_is_newest_first(): void
    {
        $old = $this->order(null, ['created_at' => '2019-01-01 10:00:00']);
        $new = $this->order(null, ['created_at' => '2024-06-01 10:00:00']);
        $mid = $this->order(null, ['created_at' => '2021-03-01 10:00:00']);

        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ListOrders::class)->assertCanSeeTableRecords([$new, $mid, $old], inOrder: true);
    }

    public function test_the_list_has_no_delete_edit_opens_for_ours_only_and_create_is_the_phone_order_form(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->fullAccess()->create());

        $this->assertTrue(OrderResource::canCreate());
        $this->assertFalse(OrderResource::canDelete($order));
        $this->assertArrayHasKey('create', OrderResource::getPages());
        // P-132 turned the edit page on (was: no edit page, 404); an imported order is sent back to its card, never to a form.
        $this->assertArrayHasKey('edit', OrderResource::getPages());
        $this->get('/admin/orders/'.$order->id.'/edit')->assertRedirect('/admin/orders/'.$order->id);
        $this->get('/admin/orders/create')->assertOk();
    }

    public function test_the_card_shows_the_order_block(): void
    {
        $order = $this->order(null, [
            'total_amount' => 3100,
            'discount_amount' => 150,
            'shipping_amount' => 70,
            'status' => OrderStatus::Paid,
            'channel' => OrderChannel::Phone,
            'comment' => 'Відділення 2, наложка',
            'created_at' => '2020-04-13 15:24:21',
        ]);

        $html = $this->card($order);

        $this->assertStringContainsString('Замовлення', $html);
        $this->assertStringContainsString((string) $order->number, $html);
        $this->assertStringContainsString('13.04.2020 18:24', $html);
        $this->assertStringContainsString('Оплачена бронь', $html);
        $this->assertStringContainsString('Телефон', $html);
        $this->assertStringContainsString('3 100 грн', $html);
        $this->assertStringContainsString('150 грн', $html);
        $this->assertStringNotContainsString('70 грн', $html, 'shipping_amount is not shown as our money (P-199)');
        $this->assertStringContainsString('Відділення 2, наложка', $html);
    }

    /** P-199: the reader must see that the total is after the discount, and that shipping is not ours. */
    public function test_the_card_says_the_total_is_after_the_discount_and_who_pays_for_delivery(): void
    {
        $order = $this->order(null, ['total_amount' => 900, 'discount_amount' => 100, 'shipping_amount' => 0]);

        $text = $this->readable($this->card($order));

        $this->assertStringContainsString('Разом до сплати 900 грн (знижку вже віднято)', $text);
        $this->assertStringContainsString('Знижка 100 грн (входить у «Разом до сплати», окремо не додається)', $text);
        $this->assertStringContainsString('Оплата доставки Одержувач платить перевізникові; у суму не входить', $text);
        $this->assertStringNotContainsString('Вартість доставки', $text);
        $this->assertDoesNotMatchRegularExpression('/доставки\s*0\s*грн/u', $text, 'a zero here would read as free delivery');

        $plain = $this->readable($this->card($this->order(null, ['total_amount' => 900, 'discount_amount' => 0])));
        $this->assertStringNotContainsString('знижку вже віднято', $plain, 'no discount, nothing to explain');
    }

    public function test_the_card_shows_the_client_block_and_nothing_of_the_address(): void
    {
        $client = $this->client('Ірина Мельник', '+38 (063) 555-44-33');
        $client->update(['city' => 'Харків', 'street' => 'вул. Гоголя 5']);
        $order = $this->order($client);

        $html = $this->card($order);

        $this->assertStringContainsString('Ірина Мельник', $html);
        $this->assertStringContainsString('+38 (063) 555-44-33', $html);
        $this->assertStringNotContainsString('Клієнт №', $html, 'P-254: the number of the client is not in the title');
        $this->assertStringNotContainsString('Харків', $html);
        $this->assertStringNotContainsString('вул. Гоголя', $html);
    }

    public function test_the_card_splits_rental_and_sale_and_shows_the_booking_beside_rental(): void
    {
        $order = $this->order();
        $this->rentalItem($order, $this->product(), '1200.00', 'Намет Denali');
        $this->saleItem($order, 'Шапка Kama');

        $html = $this->card($order);

        $this->assertStringContainsString('data-group="rental"', $html);
        $this->assertStringContainsString('data-group="sale"', $html);
        $rental = strpos($html, 'data-group="rental"');
        $sale = strpos($html, 'data-group="sale"');
        $tent = strpos($html, 'Намет Denali');
        $hat = strpos($html, 'Шапка Kama');
        $this->assertTrue($rental < $tent && $tent < $sale && $sale < $hat, 'rental line sits in the rental group, sale line in the sale group');
        $this->assertStringContainsString('06.03 — 09.03.2020', $html);
        $this->assertStringContainsString('875 грн', $html);
        $this->assertStringContainsString('1 750 грн', $html);
        $this->assertStringContainsString('1 200 грн', $html);
    }

    public function test_an_unknown_deposit_is_emptiness_with_a_reason_never_zero(): void
    {
        $order = $this->order();
        $this->rentalItem($order, $this->product(), null);
        $this->rentalItem($order, $this->product(), '1200.00');

        $html = $this->card($order);
        $deposits = $this->cells($html, 'fi-orders-deposit');

        $this->assertCount(2, $deposits);
        $this->assertSame('невідомо', $deposits[0]);
        $this->assertSame('1 200 грн', $deposits[1]);
        $this->assertStringContainsString('Легасі не зберегло суму застави', $html);
        $this->assertDoesNotMatchRegularExpression('/\d/', $deposits[0], 'an unknown deposit carries no number at all');
    }

    public function test_zero_never_appears_as_a_deposit_anywhere(): void
    {
        $order = $this->order();
        foreach (range(1, 3) as $i) {
            $this->rentalItem($order, $this->product(), null);
        }

        $html = $this->card($order);

        foreach ($this->cells($html, 'fi-orders-deposit') as $cell) {
            $this->assertDoesNotMatchRegularExpression('/\b0([,.]0+)?\b/', $cell);
        }
        $this->assertStringNotContainsString('Застава: 0', $html);
        $this->assertDoesNotMatchRegularExpression('/(?<!\d)0 грн/u', preg_replace('/(Знижка|Оплата доставки).*?<\/dd>/s', '', $html), 'no zero amount outside the genuinely zero discount and shipping');

        $list = $this->actingAs(User::factory()->fullAccess()->create())->get(OrderResource::getUrl('index'))->getContent();
        $this->assertStringNotContainsString('Застава', $list);
    }

    public function test_a_line_whose_product_is_gone_shows_the_snapshot_name_and_a_mark(): void
    {
        $order = $this->order();
        $this->rentalItem($order, null, null, 'Рюкзак Osprey Atmos 65');
        $this->rentalItem($order, $this->product(), null, 'Намет живий');

        // Livewire's own BLOCK/ENDBLOCK comments sit between the name and the mark.
        $html = preg_replace('/<!--.*?-->/s', '', $this->card($order));

        $this->assertStringContainsString('Рюкзак Osprey Atmos 65', $html);
        $this->assertSame(1, substr_count($html, '<span class="fi-orders-gone">'));
        $this->assertMatchesRegularExpression('/Рюкзак Osprey Atmos 65\s*<span class="fi-orders-gone">товару більше немає<\/span>/u', $html);
        $this->assertDoesNotMatchRegularExpression('/Намет живий\s*<span class="fi-orders-gone">/u', $html);
    }

    public function test_a_nameless_line_is_said_to_be_nameless_not_left_blank(): void
    {
        $order = $this->order();
        $this->saleItem($order, '');

        $this->assertStringContainsString('назви в легасі немає', $this->card($order));
    }

    public function test_an_event_without_an_actor_has_an_empty_who_cell(): void
    {
        $order = $this->order();
        $this->event($order);

        $html = $this->card($order);

        $this->assertSame(['—'], $this->cells($html, 'fi-orders-actor'));
        $this->assertStringContainsString('Створено зі статусом «Здано»', $html);
        $this->assertStringContainsString('22.12.2018 12:07', $html);
        $this->assertStringNotContainsString('система', mb_strtolower($html));
    }

    public function test_an_event_with_an_actor_names_them(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create(['name' => 'Менеджер Тест']);
        $this->event($order, $user->id);

        $this->assertSame(['Менеджер Тест'], $this->cells($this->card($order), 'fi-orders-actor'));
    }

    /** P-75: the origin of a row is `legacy_id`; no screen says a word about it. */
    public function test_no_screen_prints_the_legacy_import_marker(): void
    {
        $order = $this->order();
        $this->saleItem($order);
        OrderEvent::create([
            'order_id' => $order->id, 'type' => 'create', 'from_status' => null, 'to_status' => OrderStatus::Request,
            'occurred_at' => '2018-12-22 10:07:48', 'note' => null, 'legacy_id' => 100001,
        ]);

        $this->assertStringNotContainsString('legacy_import', $this->card($order));
        $this->actingAs(User::factory()->fullAccess()->create())
            ->get(OrderResource::getUrl('index'))->assertOk()->assertDontSee('legacy_import');
    }

    /** P-75: an action without a transition is named in Ukrainian, every type of the enum. */
    public function test_events_without_a_transition_are_named_in_ukrainian(): void
    {
        $order = $this->order();
        $expected = [
            'create' => 'Створення', 'process' => 'Взято в роботу', 'pay' => 'Оплата', 'complete' => 'Завершення',
            'ship' => 'Відправлення', 'edit' => 'Редагування', 'comment' => 'Коментар', 'delete' => 'Видалення',
            'restore' => 'Відновлення', 'transition' => 'Зміна статусу',
            'deposit_held' => 'Заставу взято', 'deposit_returned' => 'Заставу повернуто', 'deposit_withheld' => 'Заставу утримано',
            'offer_made' => 'Запропоновано заміну', 'offer_accepted' => 'Клієнт погодився на заміну',
            'offer_declined' => 'Клієнт відмовився від заміни', 'money_refunded' => 'Гроші за бронь повернуто',
            'booking_cancel' => 'Бронь скасовано',
        ];
        $this->assertSame(array_map(fn ($c) => $c->value, OrderEventType::cases()), array_keys($expected), 'a new type needs a word');

        foreach (array_keys($expected) as $i => $type) {
            OrderEvent::create([
                'order_id' => $order->id, 'type' => $type, 'from_status' => null, 'to_status' => null,
                'actor_id' => in_array(OrderEventType::from($type), OrderEventType::byPerson(), true) ? User::factory()->create()->id : null,
                'occurred_at' => '2024-05-01 10:'.sprintf('%02d', $i).':00', 'note' => null,
            ]);
        }

        $html = $this->card($order);
        $cells = array_map(fn ($c) => trim(preg_replace('/\s+/', ' ', strip_tags($c))), $this->column($html, 2));

        $this->assertSame(array_values($expected), $cells);
    }

    /** @param list<array{string, ?OrderStatus, ?OrderStatus}> $rows type, from, to */
    private function journal(Order $order, array $rows): void
    {
        foreach ($rows as $i => [$type, $from, $to]) {
            OrderEvent::create([
                'order_id' => $order->id, 'type' => $type, 'from_status' => $from, 'to_status' => $to,
                'occurred_at' => '2024-05-01 10:'.sprintf('%02d', $i).':00', 'note' => null,
            ]);
        }
    }

    /** P-74: a migrated order whose journal stops before its status says so, with one event or several. */
    public function test_a_migrated_order_whose_journal_stops_early_carries_the_note(): void
    {
        $single = $this->order();
        $this->journal($single, [['create', null, OrderStatus::Request]]);
        $several = $this->order();
        $this->journal($several, [['create', null, OrderStatus::Request], ['process', OrderStatus::Request, OrderStatus::Processing]]);

        foreach ([$single, $several] as $order) {
            $html = $this->card($order);
            $this->assertStringContainsString('fi-orders-journal-note', $html);
            $this->assertStringContainsString('поставила міграція', $html);
            $this->assertStringContainsString('не закрили', $html);
            $this->assertStringContainsString('записів про закриття', $html);
        }
        $this->assertStringContainsString('не продовжували взагалі', $this->card($single));
        $this->assertStringNotContainsString('не продовжували взагалі', $this->card($several));
    }

    /** P-74: a journal that reaches the status needs no note, a trailing comment does not change that. */
    public function test_a_migrated_order_whose_journal_reaches_the_status_has_no_note(): void
    {
        $order = $this->order();
        $this->journal($order, [
            ['create', null, OrderStatus::Request],
            ['complete', OrderStatus::Request, OrderStatus::Returned],
            ['comment', null, null],
        ]);

        $this->assertStringNotContainsString('fi-orders-journal-note', $this->card($order));
        $this->assertStringNotContainsString('поставила міграція', $this->card($order));
    }

    /** P-74: a live order with the very same mismatch gets no note: for it that is a defect, not history. */
    public function test_a_live_order_with_the_same_mismatch_has_no_note(): void
    {
        $order = $this->order(null, ['legacy_id' => null]);
        $this->journal($order, [['create', null, OrderStatus::Request]]);

        $this->assertNull(Order::find($order->id)->legacy_id);
        $html = $this->card($order);
        $this->assertStringNotContainsString('fi-orders-journal-note', $html);
        $this->assertStringNotContainsString('не закрили', $html);
    }

    /** P-74: the note is text only: it adds no event and touches no status. */
    public function test_the_note_adds_no_event_and_changes_no_status(): void
    {
        $order = $this->order();
        $this->journal($order, [['create', null, OrderStatus::Request]]);

        $this->card($order);

        $this->assertSame(1, OrderEvent::count());
        $this->assertSame(OrderStatus::Returned, $order->fresh()->status);
    }

    /** The text of the n-th (1-based) cell of every journal row. */
    private function column(string $html, int $n): array
    {
        preg_match('/<table class="fi-orders-table">.*?<tbody>(.*?)<\/tbody>/s', $html, $table);
        preg_match_all('/<tr>(.*?)<\/tr>/s', $table[1], $rows);
        $cells = [];
        foreach ($rows[1] as $row) {
            preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $row, $m);
            $cells[] = $m[1][$n - 1];
        }

        return $cells;
    }

    /** P-75: an employee's event and an event nobody did look different; no name is invented. */
    public function test_a_legacy_employee_is_a_generic_word_and_a_client_event_stays_empty(): void
    {
        $order = $this->order();
        foreach ([[900, '2024-05-01 10:00:00'], [null, '2024-05-01 11:00:00']] as [$legacyActor, $at]) {
            OrderEvent::create([
                'order_id' => $order->id, 'type' => 'comment', 'from_status' => null, 'to_status' => null,
                'occurred_at' => $at, 'note' => null, 'legacy_actor_id' => $legacyActor,
            ]);
        }

        $html = $this->card($order);

        $this->assertSame(['співробітник', '—'], $this->cells($html, 'fi-orders-actor'));
        $this->assertStringNotContainsString('>900<', preg_replace('/\s+/', '', $html), 'the legacy id is not shown');
    }

    /** A user, when there is one, still wins over the generic word. */
    public function test_a_real_user_wins_over_the_generic_employee_word(): void
    {
        $order = $this->order();
        $user = User::factory()->fullAccess()->create(['name' => 'Менеджер Тест']);
        OrderEvent::create([
            'order_id' => $order->id, 'type' => 'comment', 'from_status' => null, 'to_status' => null,
            'occurred_at' => '2024-05-01 10:00:00', 'actor_id' => $user->id, 'legacy_actor_id' => 900,
        ]);

        $this->assertSame(['Менеджер Тест'], $this->cells($this->card($order), 'fi-orders-actor'));
    }

    public function test_the_list_query_count_does_not_grow_with_rows(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        $count = function (): int {
            DB::flushQueryLog();
            app(OrderStatusLabels::class)->forget(); // P-91: a request reads the captions once, a test reuses one app
            app(CurrentShopSetting::class)->forget(); // P-93: same for the number format
            DB::enableQueryLog();
            Livewire::test(ListOrders::class)->assertSuccessful();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        foreach (range(1, 2) as $i) {
            $this->saleItem($this->order());
        }
        $small = $count();

        foreach (range(1, 12) as $i) {
            $order = $this->order();
            $this->saleItem($order);
            $this->saleItem($order);
        }
        $large = $count();

        $this->assertSame($small, $large, 'list queries must not depend on row count');
    }

    /** P-63: one migrated comment holds HTML; the note is text, never markup. */
    public function test_an_event_note_with_html_is_escaped_and_an_event_without_a_transition_renders(): void
    {
        $order = $this->order();
        $this->saleItem($order);
        OrderEvent::create([
            'order_id' => $order->id, 'type' => 'comment', 'from_status' => null, 'to_status' => null,
            'occurred_at' => '2024-05-01 10:00:00', 'note' => '<b>invented</b><script>alert(1)</script>',
        ]);

        $html = $this->card($order);

        $this->assertStringContainsString('&lt;b&gt;invented&lt;/b&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<b>invented', $html);
    }

    public function test_the_card_query_count_does_not_grow_with_items_and_events(): void
    {
        $user = User::factory()->fullAccess()->create();
        $this->actingAs($user);

        $count = function (Order $order): int {
            DB::flushQueryLog();
            app(OrderStatusLabels::class)->forget(); // P-91: a request reads the captions once, a test reuses one app
            app(CurrentShopSetting::class)->forget(); // P-93: same for the number format
            DB::enableQueryLog();
            $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $small = $this->order();
        $this->rentalItem($small, $this->product(), null);
        $this->event($small, $user->id);
        $smallCount = $count($small);

        $large = $this->order();
        foreach (range(1, 8) as $i) {
            $this->rentalItem($large, $i % 2 ? $this->product() : null, $i % 3 ? null : '500.00');
            $this->saleItem($large);
            $this->event($large, $i % 2 ? $user->id : null);
        }
        $largeCount = $count($large);

        $this->assertSame($smallCount, $largeCount, 'card queries must not depend on items or events');
    }

    public function test_money_is_never_shown_with_kopecks_but_is_stored_with_them(): void
    {
        $order = $this->order(null, ['total_amount' => '2313.25', 'discount_amount' => '10.5', 'shipping_amount' => '70.4999']);
        $this->rentalItem($order, $this->product(), '1200.40');

        $html = $this->card($order);
        $list = $this->actingAs(User::factory()->fullAccess()->create())->get(OrderResource::getUrl('index'))->getContent();

        $this->assertStringContainsString('2 313 грн', $html);
        $this->assertStringContainsString('2 313 грн', $list);
        $this->assertStringContainsString('1 200 грн', $html);
        foreach ([$html, $list] as $page) {
            $this->assertStringNotContainsString(',00', $page);
            $this->assertDoesNotMatchRegularExpression('/\d,\d+\s*грн/u', $page);
        }
        $this->assertSame('2313.2500', $order->fresh()->total_amount);
    }

    /**
     * P-250: the "Ціна / Днів" column is gone with its note: not in the head, not in a row, and no
     * sentence of the card explains it. The head count of the rental table matches the cells of a row.
     */
    public function test_the_per_day_column_and_its_note_are_gone(): void
    {
        $order = $this->order();
        $item = $this->rentalItem($order, $this->product(), null);
        $item->rentalBooking->update(['unit_price' => 900, 'billed_days' => 3, 'quantity' => 4, 'total_price' => 10800]);

        $html = $this->card($order);

        foreach (['Ціна / Днів', 'за одну одиницю', 'не вартість усього рядка за добу', 'fi-orders-note-perday'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        $this->assertNotContains('300 грн', $this->cells($html, 'fi-orders-num'), 'the per-day figure is not on the screen');

        $xp = new \DOMXPath(tap(new \DOMDocument, fn ($d) => @$d->loadHTML('<?xml encoding="utf-8"?>'.$html)));
        $heads = $xp->query('//div[@data-group="rental"]//thead/tr/th')->length;
        $this->assertSame($heads, $xp->query('//div[@data-group="rental"]//tbody/tr[1]/td')->length, 'one cell under every head');
        $this->assertSame(10, $heads, 'P-282: the term and its length are one head; P-292 added the row number before the thumbnail');
    }

    public function test_the_prepayment_is_thirty_percent_of_the_rental_sum_and_marked_as_calculated(): void
    {
        $order = $this->order();
        $this->rentalItem($order, $this->product(), null);

        $html = $this->card($order);

        $this->assertSame(['525 грн'], $this->cells($html, 'fi-orders-num fi-orders-prepay'));
        $this->assertStringContainsString('<th class="fi-orders-num"><span class="adm-ord-colgrip" aria-hidden="true"></span>30%</th>', $html);
        $this->assertStringNotContainsString('Бронь 30%, розрахунок', $html);
        $this->assertStringContainsString('а не платіж із легасі', $html);
        $this->assertSame('525 грн', P::prepayment('1750'));
        $this->assertNull(P::prepayment(null));
    }

    /**
     * ADR 0027's addendum: the base is the order line, not the booking. They
     * part company in one of the 3 788 rental lines — order legacy_id 1791,
     * where the line is quantity 0 at 0 грн and the booking is 1 at 2 300.
     * The line is what the client owes, so the prepayment there is zero; the
     * booking would claim 690 грн on a line the order prices at nothing.
     */
    public function test_the_prepayment_follows_the_line_not_the_booking(): void
    {
        $order = $this->order();
        $item = $this->rentalItem($order, $this->product(), null);
        $item->update(['quantity' => 0, 'total_price' => 0]);
        $item->rentalBooking->update(['quantity' => 1, 'total_price' => 2300]);

        $html = $this->card($order);

        $this->assertSame(['0 грн'], $this->cells($html, 'fi-orders-num fi-orders-prepay'));
        $this->assertStringNotContainsString('690 грн', $html);
    }

    public function test_the_unknown_hint_is_about_the_deposit_and_never_about_the_prepayment(): void
    {
        $order = $this->order();
        $this->rentalItem($order, $this->product(), null);

        $html = $this->card($order);

        $this->assertStringContainsString('title="'.P::DEPOSIT_UNKNOWN_HINT.'"', $html);
        $this->assertStringContainsString('Застава «невідомо»: '.P::DEPOSIT_UNKNOWN_HINT, $html);
        $this->assertStringNotContainsString('невідомо', implode(' ', $this->cells($html, 'fi-orders-num fi-orders-prepay')));
        $this->assertStringNotContainsString('Легасі не зберегло', implode(' ', $this->cells($html, 'fi-orders-num fi-orders-prepay')));
        $this->assertStringNotContainsString('title=', implode(' ', array_map(fn ($c) => $c, $this->rawCells($html, 'fi-orders-num fi-orders-prepay'))));
        $this->assertStringNotContainsString('Бронь «невідомо»', $html);
        $this->assertStringContainsString('<th><span class="adm-ord-colgrip" aria-hidden="true"></span>Застава</th>', $html);
        $this->assertStringNotContainsString('Застава, повертається', $html);
    }

    /**
     * P-65 set the width on this page; P-77 moved it to the panel; P-158 made it the
     * user's own choice, drawn by the card itself. The page has no width of its own.
     */
    public function test_the_order_card_page_holds_no_width_of_its_own(): void
    {
        $this->assertFalse((new \ReflectionClass(ViewOrder::class))->hasMethod('getMaxContentWidth') && (new \ReflectionMethod(ViewOrder::class, 'getMaxContentWidth'))->getDeclaringClass()->getName() === ViewOrder::class);
        $this->assertFalse((new \ReflectionProperty(ViewOrder::class, 'maxContentWidth'))->getDeclaringClass()->getName() === ViewOrder::class);

        $user = User::factory()->fullAccess()->create();
        $user->order_card_width = OrderCardWidth::Full;
        $user->save();
        $html = $this->actingAs($user)->get(OrderResource::getUrl('view', ['record' => $this->order()]))->assertOk()->getContent();

        $this->assertStringContainsString('fi-width-'.Width::Full->value, $html);
        $this->assertStringContainsString('adm-ord-card--full', $html);
    }

    /**
     * The notes explain rental-only columns. 93 of the 1 707 orders carry no
     * rental line at all, and an explanation of a table that is not on the
     * screen reads as if something were missing.
     */
    public function test_an_order_without_rental_lines_carries_no_rental_notes(): void
    {
        $order = $this->order();
        $this->saleItem($order);

        $html = $this->card($order);

        $this->assertStringNotContainsString('data-order-items-info', $html, 'no link to explanations that are not there');
        $this->assertStringNotContainsString(P::PREPAYMENT_NOTE, $html);
        $this->assertStringNotContainsString(P::DEPOSIT_UNKNOWN_HINT, $html);

        $withRental = $this->order();
        $this->rentalItem($withRental, $this->product(), null);
        $this->assertStringContainsString(P::PREPAYMENT_NOTE, $this->card($withRental));
    }

    private function named(string $name, bool $withImage = false): CatalogueProduct
    {
        $product = $this->product();
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'ru', 'name' => $name]);
        if ($withImage) {
            CatalogueImage::create(['catalogue_product_id' => $product->id, 'path' => "products/{$product->id}/a.jpg", 'original_filename' => 'a.jpg', 'ext' => 'jpg', 'width' => 800, 'height' => 600, 'sort' => 1]);
        }

        return $product;
    }

    public function test_a_thumbnail_is_there_for_a_line_with_a_product_and_absent_without_one(): void
    {
        $order = $this->order();
        $this->rentalItem($order, $this->named('Намет з фото', true), null, 'Намет з фото');
        $this->rentalItem($order, null, null, 'Зниклий рюкзак');

        $cells = array_map(fn ($c) => preg_replace('/<!--.*?-->/s', '', $c), $this->rawCells($this->card($order), 'fi-orders-thumb'));

        $this->assertCount(2, $cells);
        $this->assertStringContainsString('<img class="fi-orders-thumb-img"', $cells[0]);
        $this->assertStringContainsString('/storage/', $cells[0]);
        $this->assertSame('', trim($cells[1]), 'no product: an empty cell, not a placeholder');
    }

    public function test_a_product_without_images_has_no_thumbnail_either(): void
    {
        $order = $this->order();
        $this->rentalItem($order, $this->named('Намет без фото'), null, 'Намет без фото');

        $this->assertSame([''], array_map(fn ($c) => trim(preg_replace('/<!--.*?-->/s', '', $c)), $this->rawCells($this->card($order), 'fi-orders-thumb')));
    }

    public function test_a_differing_current_name_is_shown_beside_the_snapshot_without_a_mark(): void
    {
        $order = $this->order();
        $this->rentalItem($order, $this->named('Палатка Alfa 2+1 (нова назва)'), null, 'Палатка Alfa 2 (б/у)');

        $html = preg_replace('/<!--.*?-->/s', '', $this->card($order));

        $this->assertStringContainsString('Палатка Alfa 2 (б/у)', $html);
        $this->assertSame(1, substr_count($html, 'Актуальна назва:'));
        $this->assertStringContainsString('Палатка Alfa 2+1 (нова назва)', $html);
        $this->assertStringNotContainsString('назва змінилась', $html, 'P-69: the mark stays removed');
    }

    public function test_equal_names_are_shown_once_with_no_current_name_line(): void
    {
        $order = $this->order();
        $this->rentalItem($order, $this->named('Намет Denali'), null, 'Намет Denali');

        $html = preg_replace('/<!--.*?-->/s', '', $this->card($order));

        $this->assertSame(1, substr_count($html, 'Намет Denali'));
        $this->assertStringNotContainsString('Актуальна назва:', $html);
        $this->assertStringNotContainsString('назва змінилась', $html);
    }

    public function test_every_column_but_the_number_can_be_toggled(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $columns = Livewire::test(ListOrders::class)->instance()->getTable()->getColumns();

        $this->assertNotEmpty($columns);
        foreach ($columns as $name => $column) {
            $this->assertSame($name !== 'number', $column->isToggleable(), "column {$name}");
        }
        $this->assertArrayHasKey('number', $columns);
    }

    public function test_the_phone_in_the_list_has_no_country_prefix(): void
    {
        $this->assertSame('050 777-00-11', P::shortPhone('+38 (050) 777-00-11'));
        $this->assertSame('067 123-45-67', P::shortPhone('380671234567'));
        $this->assertSame('12345', P::shortPhone('12345'));
        $this->assertNull(P::shortPhone(null));
    }

    public function test_a_phone_of_unusual_length_is_shown_as_stored(): void
    {
        foreach (['0501234567' => '050 123-45-67', '380501234567' => '050 123-45-67'] as $in => $out) {
            $this->assertSame($out, P::shortPhone($in));
        }

        $stored = [
            '+7 912 345-67-89',        // 11 digits
            '+49 151 2345 67',         // 11 digits, spaced
            '+1 (202) 555-01-23 x',    // 11 digits with a stray letter
            '+420 777 123 456 7',      // 13 digits
            '00380501234567',          // 14 digits
            '+38 (050) 123-45-67 доб. 123456',  // 18 digits
            '12345',                   // 5 digits
        ];
        foreach ($stored as $phone) {
            $this->assertSame($phone, P::shortPhone($phone));
        }
        $this->assertSame([11, 11, 11, 13, 14, 18, 5], array_map(
            fn ($p) => strlen(preg_replace('/\D+/', '', $p)),
            $stored,
        ));
    }

    public function test_a_gone_product_shows_no_current_name_line(): void
    {
        $order = $this->order();
        $this->rentalItem($order, null, null, 'Рюкзак');

        $html = $this->card($order);

        $this->assertStringNotContainsString('Актуальна назва:', $html);
    }

    public function test_a_client_with_one_order_is_new_and_one_with_several_is_not(): void
    {
        $fresh = $this->order($this->client('Новий Клієнт', '+380501110001'));
        $regularClient = $this->client('Старий Клієнт', '+380501110002');
        $this->order($regularClient);
        $regular = $this->order($regularClient);

        $this->assertStringContainsString(P::NEW_CLIENT, $this->card($fresh));
        $this->assertStringNotContainsString(P::NEW_CLIENT, $this->card($regular));
    }

    public function test_the_card_has_no_two_blocks_with_the_same_title(): void
    {
        $order = $this->order();
        $this->rentalItem($order, $this->named('Намет'), null);
        $this->event($order);

        $pages = [
            'card' => $this->card($order),
            'screen' => $this->actingAs(User::factory()->fullAccess()->create())->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent(),
        ];

        foreach ($pages as $name => $html) {
            preg_match_all('/<h\d[^>]*fi-section-header-heading[^>]*>(.*?)<\/h\d>/s', $html, $m);
            $titles = array_map(fn ($t) => trim(strip_tags($t)), $m[1]);
            $this->assertNotEmpty($titles, "{$name}: section titles found");
            $this->assertSame($titles, array_values(array_unique($titles)), "{$name}: duplicate block titles");
            $this->assertContains('Доставка', $titles);
            $this->assertStringContainsString('Оплата доставки', $html);
        }
    }

    public function test_the_list_and_the_selected_order_are_on_one_screen_and_a_click_does_not_reload(): void
    {
        $a = $this->order($this->client('Перший Клієнт', '+380502220001'), ['legacy_id' => 7001]);
        $b = $this->order($this->client('Другий Клієнт', '+380502220002'), ['legacy_id' => 7002]);
        $this->saleItem($b, 'Позиція другого');

        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ListOrders::class)
            ->assertSee(P::EMPTY_SELECTION)
            ->assertDontSee('Позиція другого')
            ->callTableAction('select', $b)
            ->assertSet('orderId', $b->id)
            ->assertSee('Позиція другого')
            ->assertSee('Перший Клієнт')
            ->assertSee('Другий Клієнт')
            ->assertDontSee(P::EMPTY_SELECTION);

        $this->assertStringContainsString('fi-orders-screen', $this->get(OrderResource::getUrl('index'))->getContent());
        $this->assertContains('order', array_keys(
            collect((new \ReflectionProperty(ListOrders::class, 'orderId'))->getAttributes())->mapWithKeys(fn ($at) => [$at->newInstance()->as => 1])->all()
        ));
    }

    public function test_the_screen_query_count_does_not_grow_with_orders_and_lines(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        $count = function (Order $order): int {
            DB::flushQueryLog();
            app(OrderStatusLabels::class)->forget(); // P-91: a request reads the captions once, a test reuses one app
            app(CurrentShopSetting::class)->forget(); // P-93: same for the number format
            DB::enableQueryLog();
            $this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $small = $this->order();
        $this->rentalItem($small, $this->named('Один', true), null);
        $smallCount = $count($small);

        foreach (range(1, 10) as $i) {
            $this->saleItem($this->order());
        }
        $large = $this->order();
        foreach (range(1, 8) as $i) {
            $this->rentalItem($large, $i % 2 ? $this->named("Намет {$i}", true) : null, null, "Знімок {$i}");
            $this->saleItem($large);
        }

        $this->assertSame($smallCount, $count($large), 'screen queries must not depend on orders or lines');
    }

    public function test_a_stale_order_id_leaves_the_screen_empty_not_broken(): void
    {
        $this->order();
        $response = $this->actingAs(User::factory()->fullAccess()->create())->get(OrderResource::getUrl('index').'?order=999999');

        $response->assertOk();
        $response->assertSee(P::EMPTY_SELECTION);
    }

    /** Raw inner HTML of cells, tags kept. */
    private function rawCells(string $html, string $class): array
    {
        preg_match_all('/<td class="'.$class.'">(.*?)<\/td>/s', $html, $m);

        return $m[1];
    }

    /** P-173: the anchors of the "Назва" cells, as [href, target, rel, inner text]. */
    private function nameLinks(string $html): array
    {
        $html = preg_replace('/<!--.*?-->/s', '', $html);
        preg_match_all('/<a class="adm-ord-product-link" href="([^"]*)" target="([^"]*)" rel="([^"]*)">(.*?)<\/a>/s', $html, $m, PREG_SET_ORDER);

        return array_map(fn ($x) => [html_entity_decode($x[1]), $x[2], $x[3], trim(preg_replace('/\s+/', ' ', strip_tags($x[4])))], $m);
    }

    public function test_a_line_with_a_product_links_to_its_card_in_a_new_tab(): void
    {
        $order = $this->order();
        $product = $this->named('Намет Denali 2');
        $this->rentalItem($order, $product, null, 'Намет Denali 2');

        $links = $this->nameLinks($this->card($order));

        $this->assertCount(1, $links);
        $this->assertSame(CatalogueProductResource::getUrl('edit', ['record' => $product->id]), $links[0][0]);
        $this->assertStringEndsWith('/'.$product->id.'/edit', $links[0][0]);
        $this->assertSame('_blank', $links[0][1]);
        $this->assertStringContainsString('noopener', $links[0][2]);
    }

    public function test_the_link_text_is_the_snapshot_not_the_current_product_name(): void
    {
        $order = $this->order();
        $this->rentalItem($order, $this->named('Нова назва товару'), null, 'Назва під час продажу');
        $this->saleItem($order, 'Шапка без товару');

        $links = $this->nameLinks($this->card($order));

        $this->assertSame(['Назва під час продажу'], array_column($links, 3));
    }

    public function test_a_line_without_a_product_stays_plain_text(): void
    {
        $order = $this->order();
        $this->rentalItem($order, null, null, 'Рюкзак без товару');
        $this->saleItem($order, 'Шапка без товару');
        $this->saleItem($order, '');

        $html = preg_replace('/<!--.*?-->/s', '', $this->card($order));

        $this->assertSame([], $this->nameLinks($html));
        $this->assertStringNotContainsString('<a class="adm-ord-product-link"', $html);
        $this->assertStringContainsString('Рюкзак без товару', $html);
        $this->assertStringContainsString('Шапка без товару', $html);
        $this->assertStringContainsString(P::NO_NAME, $html);
    }

    public function test_the_card_query_count_of_linked_lines_does_not_grow_with_their_number(): void
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $count = function (Order $order): int {
            DB::flushQueryLog();
            app(OrderStatusLabels::class)->forget();
            app(CurrentShopSetting::class)->forget();
            DB::enableQueryLog();
            $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $one = $this->order();
        $this->rentalItem($one, $this->named('Товар 0'), null, 'Знімок 0');
        $six = $this->order();
        foreach (range(1, 6) as $i) {
            $this->rentalItem($six, $this->named("Товар {$i}"), null, "Знімок {$i}");
        }

        $oneCount = $count($one);
        $sixCount = $count($six);
        $this->assertSame($oneCount, $sixCount, 'a link per line must not cost a query per line');
    }
}
