<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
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
            'max_quantity' => 5,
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
            'actor_id' => $actorId,
            'from_status' => null,
            'to_status' => OrderStatus::Returned,
            'occurred_at' => '2018-12-22 10:07:48',
            'note' => 'legacy_import',
        ]);
    }

    private function card(Order $order): string
    {
        $response = $this->actingAs(User::factory()->staff()->create())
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

        $response = $this->actingAs(User::factory()->staff()->create())->get(OrderResource::getUrl('index'));

        $response->assertOk();
        $response->assertSee('Марія Коваль');
        $response->assertSee('+38 (050) 777-00-11');
        $response->assertSee('2 500,00 грн');
        $response->assertSee('Сайт');
        $response->assertSee('Здано');
        $response->assertSee((string) $order->legacy_id);
    }

    public function test_the_panel_menu_links_to_orders(): void
    {
        $response = $this->actingAs(User::factory()->staff()->create())->get(OrderResource::getUrl('index'));

        $response->assertSee('Замовлення');
    }

    public function test_search_finds_by_phone_in_any_notation_and_by_name(): void
    {
        $target = $this->order($this->client('Олена Шевчук', '+38 (067) 123-45-67'));
        $other = $this->order($this->client('Петро Іванов', '+38 (093) 999-88-77'));

        $this->actingAs(User::factory()->staff()->create());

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

    public function test_the_list_is_newest_first(): void
    {
        $old = $this->order(null, ['created_at' => '2019-01-01 10:00:00']);
        $new = $this->order(null, ['created_at' => '2024-06-01 10:00:00']);
        $mid = $this->order(null, ['created_at' => '2021-03-01 10:00:00']);

        $this->actingAs(User::factory()->staff()->create());

        Livewire::test(ListOrders::class)->assertCanSeeTableRecords([$new, $mid, $old], inOrder: true);
    }

    public function test_the_list_has_no_create_edit_or_delete(): void
    {
        $order = $this->order();
        $this->actingAs(User::factory()->staff()->create());

        $this->assertFalse(OrderResource::canCreate());
        $this->assertFalse(OrderResource::canEdit($order));
        $this->assertFalse(OrderResource::canDelete($order));
        $this->assertArrayNotHasKey('create', OrderResource::getPages());
        $this->assertArrayNotHasKey('edit', OrderResource::getPages());
        $this->get('/admin/orders/'.$order->id.'/edit')->assertNotFound();
        $this->get('/admin/orders/create')->assertNotFound();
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
        $this->assertStringContainsString((string) $order->legacy_id, $html);
        $this->assertStringContainsString('13.04.2020 15:24', $html);
        $this->assertStringContainsString('Оплачена бронь', $html);
        $this->assertStringContainsString('Телефон', $html);
        $this->assertStringContainsString('3 100,00 грн', $html);
        $this->assertStringContainsString('150,00 грн', $html);
        $this->assertStringContainsString('70,00 грн', $html);
        $this->assertStringContainsString('Відділення 2, наложка', $html);
    }

    public function test_the_card_shows_the_client_block_and_nothing_of_the_address(): void
    {
        $client = $this->client('Ірина Мельник', '+38 (063) 555-44-33');
        $client->update(['city' => 'Харків', 'street' => 'вул. Гоголя 5']);
        $order = $this->order($client);

        $html = $this->card($order);

        $this->assertStringContainsString('Ірина Мельник', $html);
        $this->assertStringContainsString('+38 (063) 555-44-33', $html);
        $this->assertStringContainsString('Клієнт №', $html);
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
        $this->assertStringContainsString('06.03.2020 — 09.03.2020', $html);
        $this->assertStringContainsString('875,00 грн', $html);
        $this->assertStringContainsString('1 750,00 грн', $html);
        $this->assertStringContainsString('1 200,00 грн', $html);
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
        $this->assertSame('1 200,00 грн', $deposits[1]);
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
        $this->assertStringNotContainsString('0,00 грн', str_replace(['150,00', '1 750,00', '875,00'], '', preg_replace('/(Знижка|Доставка).*?<\/dd>/s', '', $html)));

        $list = $this->actingAs(User::factory()->staff()->create())->get(OrderResource::getUrl('index'))->getContent();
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
        $this->assertStringContainsString('22.12.2018 10:07', $html);
        $this->assertStringNotContainsString('система', mb_strtolower($html));
    }

    public function test_an_event_with_an_actor_names_them(): void
    {
        $order = $this->order();
        $user = User::factory()->staff()->create(['name' => 'Менеджер Тест']);
        $this->event($order, $user->id);

        $this->assertSame(['Менеджер Тест'], $this->cells($this->card($order), 'fi-orders-actor'));
    }

    public function test_the_list_query_count_does_not_grow_with_rows(): void
    {
        $this->actingAs(User::factory()->staff()->create());

        $count = function (): int {
            DB::flushQueryLog();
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

    public function test_the_card_query_count_does_not_grow_with_items_and_events(): void
    {
        $user = User::factory()->staff()->create();
        $this->actingAs($user);

        $count = function (Order $order) use ($user): int {
            DB::flushQueryLog();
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
}
