<?php

namespace Tests\Feature\Orders\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Etl\LegacyDeliveryMethod;
use App\Modules\Orders\Etl\LegacyOrderSource;
use App\Modules\Orders\Etl\OrderImporter;
use App\Modules\Orders\Etl\OrdersImportBlocked;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Orders\FakeLegacyOrderSource;
use Tests\TestCase;

/** P-273: the delivery of migrated orders. Every value here is invented. */
class OrderDeliveryEtlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'p273', 'servicing_days' => 1, 'legacy_id' => 10]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'is_available' => true, 'sort' => 0, 'legacy_id' => 100]);
        $client = Client::create(['name' => 'Вигадане Ім’я', 'source_site' => ClientSource::Prokat]);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => 501]);
    }

    private function source(): FakeLegacyOrderSource
    {
        return (new FakeLegacyOrderSource)
            ->addOrder(1, 501)->addSaleItem(1001, 1, 10, 100)->addDelivery(1, 'Самовывоз', 'Вигадане місто', 'Вигадана вулиця 1')
            ->addOrder(2, 501)->addSaleItem(1002, 2, 10, 100)->addDelivery(2, 'Доставка Новою Поштою', 'Місто Ñ', '')
            ->addOrder(3, 501)->addSaleItem(1003, 3, 10, 100)->addDelivery(3, 'Бесплатная доставка Новой Почтой', '', null)
            ->addOrder(4, 501)->addSaleItem(1004, 4, 10, 100)
            ->addOrder(5, 501)->addSaleItem(1005, 5, 10, 100)->addDelivery(5, 'Самовивіз', null, null)
            ->addOrder(6, 501)->addSaleItem(1006, 6, 10, 100)->addDelivery(6, 'Доставка Новой Почтой', 'Місто N', null);
    }

    private function bind(FakeLegacyOrderSource $source): void
    {
        $this->app->instance(LegacyOrderSource::class, $source);
    }

    public function test_five_spellings_map_into_two_values_and_address_is_never_reached(): void
    {
        $this->assertSame(DeliveryMethod::Pickup, LegacyDeliveryMethod::fromShippingName('Самовывоз'));
        $this->assertSame(DeliveryMethod::Pickup, LegacyDeliveryMethod::fromShippingName('Самовивіз'));
        $this->assertSame(DeliveryMethod::NovaPoshtaBranch, LegacyDeliveryMethod::fromShippingName('Доставка Новой Почтой'));
        $this->assertSame(DeliveryMethod::NovaPoshtaBranch, LegacyDeliveryMethod::fromShippingName('Доставка Новою Поштою'));
        $this->assertSame(DeliveryMethod::NovaPoshtaBranch, LegacyDeliveryMethod::fromShippingName('Бесплатная доставка Новой Почтой'));
        $this->assertNull(LegacyDeliveryMethod::fromShippingName('Доставка кур’єром'));
        $this->assertNull(LegacyDeliveryMethod::fromShippingName('самовывоз'), 'matching is byte for byte');
        $this->assertNotContains(DeliveryMethod::Address, LegacyDeliveryMethod::MAP);
    }

    public function test_delivery_is_written_and_an_order_without_it_stays_empty(): void
    {
        $this->bind($this->source());
        $this->app->make(OrderImporter::class)->import();

        $by = fn (int $id) => Order::where('legacy_id', $id)->firstOrFail();
        $this->assertSame(DeliveryMethod::Pickup, $by(1)->delivery_method);
        $this->assertSame('Вигадане місто', $by(1)->delivery_city);
        $this->assertSame('Вигадана вулиця 1', $by(1)->delivery_address);

        $this->assertSame(DeliveryMethod::NovaPoshtaBranch, $by(2)->delivery_method);
        $this->assertNull($by(2)->delivery_address, 'an empty string is "unknown", not an empty address');

        $this->assertSame(DeliveryMethod::NovaPoshtaBranch, $by(3)->delivery_method);
        $this->assertNull($by(3)->delivery_city);
        $this->assertSame('0.0000', (string) $by(3)->shipping_amount, 'free delivery writes no price of its own');

        $none = $by(4);
        $this->assertNull($none->delivery_method, 'no params in legacy: not pickup by default');
        $this->assertNull($none->delivery_city);
        $this->assertNull($none->delivery_address);

        $this->assertSame(DeliveryMethod::Pickup, $by(5)->delivery_method);
        $this->assertNull($by(5)->delivery_city);
        $this->assertNull($by(5)->delivery_branch_name);
        $this->assertNull($by(5)->delivery_branch_address);
        $this->assertSame(0, Order::where('delivery_method', DeliveryMethod::Address->value)->count());
    }

    public function test_second_run_changes_nothing(): void
    {
        $this->bind($this->source());
        $first = $this->app->make(OrderImporter::class)->import();
        $before = Order::orderBy('id')->get(['id', 'delivery_method', 'delivery_city', 'delivery_address', 'updated_at'])->toArray();

        $second = $this->app->make(OrderImporter::class)->import();

        $this->assertSame(6, $first->ordersCreated);
        $this->assertSame([0, 0, 6], [$second->ordersCreated, $second->ordersUpdated, $second->ordersUnchanged]);
        $this->assertSame($before, Order::orderBy('id')->get(['id', 'delivery_method', 'delivery_city', 'delivery_address', 'updated_at'])->toArray());
        $this->assertSame(Order::count(), 6);
    }

    public function test_an_unknown_spelling_stops_the_import_and_names_itself(): void
    {
        $this->bind($this->source()->addOrder(7, 501)->addSaleItem(1007, 7, 10, 100)->addDelivery(7, 'Доставка кур’єром', 'Місто'));

        try {
            $this->app->make(OrderImporter::class)->import();
            $this->fail('the import must stop');
        } catch (OrdersImportBlocked $e) {
            $this->assertSame(['Доставка кур’єром' => [7]], $e->unknownDelivery);
        }
        $this->assertSame(0, Order::count());

        $this->artisan('orders:import')
            ->expectsOutputToContain('Unknown delivery method "Доставка кур’єром" (1 orders), shop_order.id: 7')
            ->assertFailed();
        $this->assertSame(0, Order::count());
    }

    public function test_an_empty_shipping_name_is_not_guessed_either(): void
    {
        $this->bind($this->source()->addOrder(7, 501)->addSaleItem(1007, 7, 10, 100)->addDelivery(7, '', 'Місто'));

        $this->artisan('orders:import')->expectsOutputToContain('(empty string)')->assertFailed();
        $this->assertSame(0, Order::count());
    }

    public function test_own_orders_are_not_touched(): void
    {
        $own = Order::create([
            'site' => 'prokat', 'customer_id' => Client::first()->id, 'status' => OrderStatus::Request, 'currency' => 'UAH', 'total_amount' => '100.0000', 'discount_amount' => '0.0000', 'shipping_amount' => '0.0000',
            'delivery_method' => DeliveryMethod::Address, 'delivery_city' => 'Своє місто', 'delivery_address' => 'Своя адреса',
        ]);
        $snapshot = $own->fresh()->only(['delivery_method', 'delivery_city', 'delivery_address', 'delivery_branch_name', 'updated_at']);

        $this->bind($this->source());
        $this->artisan('orders:import', ['--verify' => true])->assertSuccessful();

        $this->assertNull($own->fresh()->legacy_id);
        $this->assertEquals($snapshot, $own->fresh()->only(['delivery_method', 'delivery_city', 'delivery_address', 'delivery_branch_name', 'updated_at']));
        $this->assertSame(7, Order::count());
        $this->assertSame(6, Order::whereNotNull('legacy_id')->count());
    }

    public function test_verify_sees_the_delivery_and_goes_red_when_it_differs(): void
    {
        $this->bind($this->source());
        $this->artisan('orders:import')->assertSuccessful();
        $this->artisan('orders:verify')->expectsOutputToContain('[OK] delivery_method = pickup: legacy=2 app=2')->assertSuccessful();

        // Ñ against N: the app collation ignores diacritics, the comparison must not
        Order::where('legacy_id', 2)->update(['delivery_city' => 'Місто N']);
        $this->artisan('orders:verify')
            ->expectsOutputToContain('[MISMATCH] замовлень: спосіб, місто й адреса збігаються з легасі (місто й адреса побайтово): legacy=6 app=5')
            ->assertFailed();
    }

    public function test_verify_goes_red_on_a_method_that_lost_its_value(): void
    {
        $this->bind($this->source());
        $this->artisan('orders:import')->assertSuccessful();
        Order::where('legacy_id', 4)->update(['delivery_method' => DeliveryMethod::Pickup->value]);

        $this->artisan('orders:verify')->expectsOutputToContain('[MISMATCH] замовлень без способу доставки')->assertFailed();
    }
}
