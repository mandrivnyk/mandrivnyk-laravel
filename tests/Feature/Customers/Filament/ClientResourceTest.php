<?php

namespace Tests\Feature\Customers\Filament;

use App\Models\User;
use App\Modules\Customers\Filament\ClientCardPresenter;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Filament\Resources\Clients\Pages\ListClients;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-61-clients-admin.md: read-only client list and card. All data is
 * invented here. The screens are also requested over real HTTP, since only the
 * provider's discovery makes a resource visible to the panel.
 */
class ClientResourceTest extends TestCase
{
    use RefreshDatabase;

    private function client(string $name, ?string $phone, array $links = [['prokat', 1]], array $extra = []): Client
    {
        $client = Client::create(array_merge([
            'name' => $name,
            'phone' => $phone,
            'phone_key' => $phone === null ? null : substr(preg_replace('/\D+/', '', $phone), -9),
            'source_site' => $links[0][0] ?? 'prokat',
        ], $extra));

        foreach ($links as [$source, $id]) {
            ClientLegacyLink::create(['client_id' => $client->id, 'source' => $source, 'legacy_contact_id' => $id]);
        }

        return $client;
    }

    private function order(Client $client, string $site = 'prokat', ?string $dateFrom = null): Order
    {
        static $n = 0;
        $n++;

        $order = Order::create([
            'site' => $site,
            'customer_id' => $client->id,
            'status' => OrderStatus::Returned,
            'channel' => OrderChannel::Site,
            'currency' => 'UAH',
            'total_amount' => 1750,
            'discount_amount' => 0,
            'shipping_amount' => 0,
            'legacy_id' => 5000 + $n,
        ]);

        if ($dateFrom !== null) {
            $location = Location::firstOrCreate(['code' => 'cl-loc'], ['name' => 'Тест', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
            $category = CatalogueCategory::create(['sort' => $n, 'is_active' => true]);
            $product = CatalogueProduct::create([
                'catalogue_category_id' => $category->id, 'slug' => "client-product-{$n}",
                'is_rentable' => true, 'servicing_days' => 1,
            ]);
            RentalBooking::create([
                'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
                'order_id' => $order->id, 'catalogue_product_id' => $product->id, 'quantity' => 1,
                'date_from' => $dateFrom, 'date_to' => $dateFrom, 'billed_days' => 1, 'is_weekend' => false,
                'unit_price' => 100, 'total_price' => 100, 'deposit_amount' => null,
                'status' => BookingStatus::Returned, 'channel' => 'site',
            ]);
        }

        return $order;
    }

    private function staff(): User
    {
        return User::factory()->fullAccess()->create();
    }

    public function test_the_list_opens_over_http_and_shows_the_columns(): void
    {
        $client = $this->client('Марія Коваль', '+38 (050) 777-00-11', [['prokat', 1234]]);
        $this->order($client, 'prokat', '2020-03-06');
        $this->order($client, 'prokat', '2021-07-15');

        $response = $this->actingAs($this->staff())->get(ClientResource::getUrl('index'));

        $response->assertOk();
        $response->assertSee('Марія Коваль');
        $response->assertSee('+38 (050) 777-00-11');
        $response->assertSee('прокат #1234');
        $response->assertSee('15.07.2021');
        $response->assertDontSee('06.03.2020');
        $response->assertSee('Клієнти');
    }

    public function test_search_finds_by_phone_in_any_notation_and_by_name(): void
    {
        $target = $this->client('Олена Шевчук', '+38 (067) 123-45-67');
        $second = $this->client('Андрій Мельник', '067-123-45-67', [['prokat', 2]]);
        $other = $this->client('Петро Іванов', '+38 (093) 999-88-77', [['prokat', 3]]);

        $this->actingAs($this->staff());

        foreach (['0671234567', '067 123', '+38 (067) 123-45-67', '671234567', '380671234567'] as $term) {
            Livewire::test(ListClients::class)
                ->searchTable($term)
                ->assertCanSeeTableRecords([$target, $second])
                ->assertCanNotSeeTableRecords([$other]);
        }

        Livewire::test(ListClients::class)
            ->searchTable('Шевчук')
            ->assertCanSeeTableRecords([$target])
            ->assertCanNotSeeTableRecords([$other, $second]);
    }

    public function test_search_finds_a_differently_written_phone_and_names_in_any_order(): void
    {
        // P-66: stored "0671234567", searched in every other notation.
        $target = $this->client('Олена Шевчук', '0671234567');
        $other = $this->client('Петро Іванов', '0939998877', [['prokat', 3]]);

        $this->actingAs($this->staff());

        foreach (['+38 (067) 123-45-67', '0671234567', '067 123 45 67', '671234567'] as $term) {
            Livewire::test(ListClients::class)
                ->searchTable($term)
                ->assertCanSeeTableRecords([$target])
                ->assertCanNotSeeTableRecords([$other]);
        }

        foreach (['Шевчук Олена', 'Олена Шевчук', 'шевчук'] as $term) {
            Livewire::test(ListClients::class)
                ->searchTable($term)
                ->assertCanSeeTableRecords([$target])
                ->assertCanNotSeeTableRecords([$other]);
        }

        $intl = $this->client('Марія Коваль', '+38 (050) 777-00-11', [['prokat', 4]]);
        Livewire::test(ListClients::class)
            ->searchTable('0507770011')
            ->assertCanSeeTableRecords([$intl])
            ->assertCanNotSeeTableRecords([$target, $other]);
    }

    public function test_a_shop_client_with_zero_orders_says_why(): void
    {
        $shop = $this->client('Магазинний Клієнт', '+38 (050) 100-00-03', [['shop', 11]]);
        $rental = $this->client('Прокатний Клієнт', '+38 (050) 100-00-04', [['prokat', 12]]);
        $withOrders = $this->client('Магазин Із Замовленням', '+38 (050) 100-00-05', [['shop', 13]]);
        $this->order($withOrders, 'shop');

        $html = $this->actingAs($this->staff())
            ->get(ClientResource::getUrl('index'))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, 'замовлення в базі магазину, ще не перенесені'));

        $note = fn (Client $c) => ClientCardPresenter::zeroOrdersNote(
            Client::query()->with('legacyLinks')->withCount('orders')->findOrFail($c->id)
        );
        $this->assertNotNull($note($shop));
        $this->assertNull($note($rental));
        $this->assertNull($note($withOrders));
    }

    public function test_the_list_shows_orders_count_and_last_rental_exactly(): void
    {
        $client = $this->client('Іра Лис', '+38 (050) 100-00-01');
        $this->order($client, 'prokat', '2019-05-01');
        $this->order($client, 'prokat', '2022-02-02');
        $this->order($client);
        $none = $this->client('Без Замовлень', '+38 (050) 100-00-02', [['prokat', 9]]);

        $this->actingAs($this->staff());

        $rows = Livewire::test(ListClients::class)->assertCanSeeTableRecords([$client, $none]);
        $component = $rows->instance();
        $records = $component->getTableRecords()->keyBy('id');

        $this->assertSame(3, $records[$client->id]->orders_count);
        $this->assertSame('2022-02-02', substr((string) $records[$client->id]->rental_bookings_max_date_from, 0, 10));
        $this->assertSame(0, $records[$none->id]->orders_count);
        $this->assertNull($records[$none->id]->rental_bookings_max_date_from);
    }

    public function test_the_card_shows_both_origins_of_a_glued_client(): void
    {
        $glued = $this->client('Склеєний Клієнт', '+38 (067) 555-12-12', [['prokat', 1234], ['shop', 567]]);

        $html = $this->actingAs($this->staff())
            ->get(ClientResource::getUrl('view', ['record' => $glued]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('прокат #1234, магазин #567', $html);
        $this->assertStringContainsString('Склеєно з кількох контактів легасі', $html);
    }

    public function test_a_single_origin_client_is_not_called_glued(): void
    {
        $single = $this->client('Один Сайт', '+38 (067) 555-12-13', [['shop', 77]]);

        $this->actingAs($this->staff())
            ->get(ClientResource::getUrl('view', ['record' => $single]))
            ->assertOk()
            ->assertSee('магазин #77')
            ->assertDontSee('Склеєно з кількох');
    }

    public function test_the_card_shows_orders_of_both_sites_with_links_to_the_order_card(): void
    {
        $glued = $this->client('Склеєний Клієнт', '+38 (067) 555-12-12', [['prokat', 1], ['shop', 2]]);
        $fromProkat = $this->order($glued, 'prokat');
        $fromShop = $this->order($glued, 'shop');
        $stranger = $this->order($this->client('Чужий', '+38 (067) 000-00-00', [['prokat', 3]]));

        $html = $this->actingAs($this->staff())
            ->get(ClientResource::getUrl('view', ['record' => $glued]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(OrderResource::getUrl('view', ['record' => $fromProkat]), $html);
        $this->assertStringContainsString(OrderResource::getUrl('view', ['record' => $fromShop]), $html);
        $this->assertStringNotContainsString(OrderResource::getUrl('view', ['record' => $stranger]), $html);
        $this->assertStringContainsString('магазин', $html);
    }

    public function test_a_missing_address_is_emptiness_not_a_dash_or_a_city(): void
    {
        $bare = $this->client('Без Адреси', '+38 (050) 321-00-00');
        $full = $this->client('З Адресою', '+38 (050) 321-00-01', [['prokat', 5]], [
            'city' => 'Тестове', 'street' => 'Вигадана 1', 'np_branch' => 'Відділення 12',
        ]);

        $this->actingAs($this->staff());

        $this->get(ClientResource::getUrl('view', ['record' => $bare]))
            ->assertOk()
            ->assertSee('адреси немає')
            ->assertDontSee('Відділення Нової Пошти');

        $this->get(ClientResource::getUrl('view', ['record' => $full]))
            ->assertOk()
            ->assertSee('Тестове, Вигадана 1')
            ->assertSee('Відділення 12')
            ->assertDontSee('адреси немає');
    }

    public function test_there_is_no_create_edit_or_delete(): void
    {
        $client = $this->client('Іван Тест', '+38 (050) 000-11-22');

        $this->actingAs($this->staff());

        $this->get('/admin/clients/'.$client->id.'/edit')->assertNotFound();
        $this->get('/admin/clients/create')->assertNotFound();
        $this->assertFalse(ClientResource::canCreate());
        $this->assertFalse(ClientResource::canEdit($client));
        $this->assertFalse(ClientResource::canDelete($client));
        $this->assertFalse(ClientResource::canDeleteAny());
    }

    public function test_a_non_staff_user_cannot_open_the_list(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(ClientResource::getUrl('index'))
            ->assertForbidden();
    }

    public function test_the_list_query_count_does_not_grow_with_clients_and_orders(): void
    {
        $this->actingAs($this->staff());

        $count = function (): int {
            DB::flushQueryLog();
            app(\App\Modules\Orders\Labels\OrderStatusLabels::class)->forget(); // P-91: a request reads the captions once, a test reuses one app
            DB::enableQueryLog();
            Livewire::test(ListClients::class)->assertSuccessful();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->order($this->client('Малий Один', '+38 (050) 200-00-01', [['prokat', 100]]), 'prokat', '2020-01-01');
        $small = $count();

        foreach (range(1, 12) as $i) {
            $c = $this->client("Клієнт {$i}", sprintf('+38 (050) 300-00-%02d', $i), [['prokat', 200 + $i], ['shop', 300 + $i]]);
            $this->order($c, 'prokat', '2021-01-0'.min($i, 9));
            $this->order($c, 'shop');
        }
        $large = $count();

        $this->assertSame($small, $large, 'list queries must not depend on clients or orders');
    }

    /**
     * P-66: the counter above runs the list without a search term, so it says
     * nothing about the search itself. A phone search is one more condition on
     * the main select, not a lookup per row — this holds it to that.
     */
    public function test_a_search_does_not_add_a_query_per_row(): void
    {
        $this->actingAs($this->staff());

        $count = function (string $term): int {
            DB::flushQueryLog();
            app(\App\Modules\Orders\Labels\OrderStatusLabels::class)->forget(); // P-91: a request reads the captions once, a test reuses one app
            DB::enableQueryLog();
            Livewire::test(ListClients::class)->searchTable($term)->assertSuccessful();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->client('Пошук Один', '+38 (050) 400-00-01', [['prokat', 400]]);
        $small = $count('050');

        foreach (range(1, 12) as $i) {
            $c = $this->client("Пошук {$i}", sprintf('+38 (050) 400-10-%02d', $i), [['prokat', 410 + $i], ['shop', 420 + $i]]);
            $this->order($c, 'prokat', '2021-02-0'.min($i, 9));
        }

        $this->assertSame($small, $count('050'), 'a phone search must not cost a query per row');
        $this->assertSame($small, $count('Пошук'), 'nor must a name search');
    }

    public function test_the_card_query_count_does_not_grow_with_orders(): void
    {
        $this->actingAs($this->staff());

        $count = function (Client $client): int {
            DB::flushQueryLog();
            app(\App\Modules\Orders\Labels\OrderStatusLabels::class)->forget(); // P-91: a request reads the captions once, a test reuses one app
            app(\App\Modules\Rental\Models\CurrentShopSetting::class)->forget(); // P-286: every measured request asks for the grid, as a request of its own does
            DB::enableQueryLog();
            $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $small = $this->client('Малий', '+38 (050) 400-00-01', [['prokat', 1]]);
        $this->order($small);
        $smallCount = $count($small);

        $large = $this->client('Великий', '+38 (050) 400-00-02', [['prokat', 2], ['shop', 3]]);
        foreach (range(1, 10) as $i) {
            $this->order($large, $i % 2 ? 'prokat' : 'shop');
        }
        $largeCount = $count($large);

        $this->assertSame($smallCount, $largeCount, 'card queries must not depend on the number of orders');
    }
}
