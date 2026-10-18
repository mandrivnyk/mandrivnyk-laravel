<?php

namespace Tests\Feature\Orders\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Etl\LegacyOrderSource;
use App\Modules\Orders\Etl\OrderImporter;
use App\Modules\Orders\Etl\OrderReconciler;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Orders\FakeLegacyOrderSource;
use Tests\TestCase;

/**
 * P-331: an order the source no longer selects is the one case where silence costs money. The import
 * never removes it, names it by legacy_id on every run and ends red; the reconciliation names it too.
 * All data is invented.
 */
class OrderVanishedFromSourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'p331o', 'servicing_days' => 1, 'legacy_id' => 10]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'is_available' => true, 'sort' => 0, 'legacy_id' => 100]);
        $client = Client::create(['name' => 'Вигадане Ім’я', 'source_site' => ClientSource::Prokat]);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => 501]);
    }

    private function full(): FakeLegacyOrderSource
    {
        return (new FakeLegacyOrderSource)
            ->addOrder(1, 501, total: '500.0000')->addRentalItem(1001, 1, 9001, 10, 100, price: '500.0000', deposit: '300.0000')
            ->addOrder(2, 501, total: '700.0000')->addRentalItem(1002, 2, 9002, 10, 100, price: '700.0000')->addSaleItem(1003, 2, 10, 100);
    }

    /** The same source with order 2 turned `deleted` in the legacy. */
    private function withoutOrder2(): FakeLegacyOrderSource
    {
        return (new FakeLegacyOrderSource)
            ->addOrder(1, 501, total: '500.0000')->addRentalItem(1001, 1, 9001, 10, 100, price: '500.0000', deposit: '300.0000')
            ->addExcluded(2);
    }

    public function test_a_vanished_order_is_named_and_nothing_is_removed(): void
    {
        (new OrderImporter($this->full()))->import();
        $money = (string) Order::sum('total_amount');

        $summary = (new OrderImporter($this->withoutOrder2()))->import();

        $this->assertSame([2], $summary->staleOrderIds);
        $this->assertSame([1002, 1003], $summary->staleItemIds);
        $this->assertSame([9002], $summary->staleBookingIds);
        $this->assertTrue($summary->hasStale());
        $this->assertSame(2, Order::count());
        $this->assertSame(3, OrderItem::count());
        $this->assertSame(2, RentalBooking::count());
        $this->assertSame(2, OrderEvent::count());
        $this->assertSame($money, (string) Order::sum('total_amount'));
    }

    public function test_the_command_ends_red_and_names_the_ids_only(): void
    {
        (new OrderImporter($this->full()))->import();
        $this->app->instance(LegacyOrderSource::class, $this->withoutOrder2());

        $this->artisan('orders:import')
            ->expectsOutputToContain('Orders no longer selected in legacy, left alone (shop_order.id): 1, legacy_id: 2')
            ->expectsOutputToContain('items (shop_order_items.id): 2, legacy_id: 1002, 1003')
            ->expectsOutputToContain('they hold money and history')
            ->doesntExpectOutputToContain('Вигадан')
            ->assertFailed();

        $this->assertSame(2, Order::count());
    }

    public function test_with_nothing_vanished_the_command_stays_green(): void
    {
        $this->app->instance(LegacyOrderSource::class, $this->full());

        $this->artisan('orders:import')->assertSuccessful();
        $this->artisan('orders:import')->assertSuccessful();
    }

    public function test_the_reconciliation_names_the_vanished_order_and_is_not_weakened(): void
    {
        (new OrderImporter($this->full()))->import();
        $source = $this->withoutOrder2();

        $report = (new OrderReconciler($source))->run();
        $text = implode("\n", $report->lines);

        $this->assertFalse($report->ok);
        $this->assertStringContainsString('[MISMATCH] перенесених замовлень, яких легасі вже не віддає (мають лишатися 0): legacy=0 app=1', $text);
        $this->assertStringContainsString('замовлення, shop_order.id: 1, legacy_id: 2', $text);
        $this->assertStringContainsString('[MISMATCH] замовлень (COUNT): legacy=1 app=2', $text, 'the COUNT stays as strict as it was');
    }
}
