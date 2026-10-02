<?php

namespace Tests\Feature\Orders\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Etl\LegacyOrderSource;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Orders\FakeLegacyOrderSource;
use Tests\TestCase;

/** P-59: the commands run, exit by the reconciliation and print aggregates and legacy ids only. */
class OrdersCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'p59c', 'max_quantity' => 5, 'servicing_days' => 1, 'legacy_id' => 10]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'is_available' => true, 'sort' => 0, 'legacy_id' => 100]);
        $client = Client::create(['name' => 'Вигадане Ім’я', 'source_site' => ClientSource::Prokat]);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => 501]);
    }

    private function bind(FakeLegacyOrderSource $source): void
    {
        $this->app->instance(LegacyOrderSource::class, $source);
    }

    public function test_import_with_verify_succeeds_and_prints_no_personal_value(): void
    {
        $this->bind((new FakeLegacyOrderSource)
            ->addOrder(1, 501, total: '500.0000', comment: 'Вигадана нотатка')
            ->addRentalItem(1001, 1, 9001, 10, 100, name: 'Вигадана назва', price: '500.0000', deposit: '300.0000'));

        $this->artisan('orders:import', ['--verify' => true])
            ->expectsOutputToContain('Orders: created 1')
            ->doesntExpectOutputToContain('Вигадан')
            ->assertSuccessful();

        $this->assertSame(1, Order::count());
    }

    public function test_verify_fails_on_an_empty_database(): void
    {
        $this->bind((new FakeLegacyOrderSource)->addOrder(1, 501, total: '100.0000')->addSaleItem(1001, 1, 10, 100));

        $this->artisan('orders:verify')->assertFailed();
    }

    public function test_verify_passes_after_import(): void
    {
        $this->bind((new FakeLegacyOrderSource)->addOrder(1, 501, total: '100.0000')->addSaleItem(1001, 1, 10, 100));
        $this->artisan('orders:import')->assertSuccessful();

        $this->artisan('orders:verify')->assertSuccessful();
    }

    public function test_an_unlinked_item_is_imported_counted_and_verified(): void
    {
        $this->bind((new FakeLegacyOrderSource)
            ->addOrder(1, 501, total: '100.0000')->addSaleItem(1001, 1, 10, 555, name: 'Вигадана назва'));

        $this->artisan('orders:import', ['--verify' => true])
            ->expectsOutputToContain('Items written with empty catalogue keys (product not in our catalogue): rental 0, sale 1, total 1, in 1 orders')
            ->doesntExpectOutputToContain('Вигадана')
            ->assertSuccessful();
    }

    public function test_a_blocked_import_fails_and_names_legacy_ids_only(): void
    {
        $this->bind((new FakeLegacyOrderSource)
            ->addOrder(1, 501, total: '100.0000', comment: 'Вигадана нотатка')->addSaleItem(1001, 1, 10, 100)
            ->addOrder(2, 999, total: '100.0000')->addSaleItem(1002, 2, 10, 100)
            ->addOrder(3, 501, total: '100.0000')->addRentalItem(1003, 3, 9003, 10, 100, rentalQuantity: '0.000'));

        $this->artisan('orders:import')
            ->expectsOutputToContain('Orders without a client, shop_order.id (1): 2')
            ->expectsOutputToContain('Rental rows with a bad quantity, shop_order_items.id (1): 1003')
            ->doesntExpectOutputToContain('Вигадана')
            ->assertFailed();

        $this->assertSame(0, Order::count());
    }
}
