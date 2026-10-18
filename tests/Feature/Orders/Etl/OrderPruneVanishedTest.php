<?php

namespace Tests\Feature\Orders\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Etl\LegacyOrderSource;
use App\Modules\Orders\Etl\OrderImporter;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Orders\FakeLegacyOrderSource;
use Tests\TestCase;

/**
 * P-333: the one path that removes an order. Ids by hand, only what the source no longer gives,
 * only when nothing else holds it, counted per table. All data is invented.
 */
class OrderPruneVanishedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'p333o', 'servicing_days' => 1, 'legacy_id' => 10]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'is_available' => true, 'sort' => 0, 'legacy_id' => 100]);
        $client = Client::create(['name' => 'Вигадане Ім’я', 'source_site' => ClientSource::Prokat]);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => 501]);

        $full = (new FakeLegacyOrderSource)
            ->addOrder(1, 501, total: '500.0000')->addRentalItem(1001, 1, 9001, 10, 100, price: '500.0000')
            ->addOrder(2, 501, total: '700.0000')->addRentalItem(1002, 2, 9002, 10, 100, price: '700.0000')->addSaleItem(1003, 2, 10, 100)
            ->addOrder(3, 501, total: '100.0000')->addSaleItem(1004, 3, 10, 100);
        (new OrderImporter($full))->import();

        // Order 2 turns deleted in the source; order 3 stays selected; 1 stays.
        $this->app->instance(LegacyOrderSource::class, (new FakeLegacyOrderSource)
            ->addOrder(1, 501, total: '500.0000')->addRentalItem(1001, 1, 9001, 10, 100, price: '500.0000')
            ->addOrder(3, 501, total: '100.0000')->addSaleItem(1004, 3, 10, 100)
            ->addExcluded(2));
    }

    public function test_without_apply_nothing_is_removed(): void
    {
        $this->artisan('orders:prune-vanished', ['legacy_ids' => [2]])->expectsOutputToContain('Dry run')->assertSuccessful();

        $this->assertSame(3, Order::count());
    }

    public function test_apply_removes_exactly_the_named_order_with_its_items_bookings_and_events(): void
    {
        $this->artisan('orders:prune-vanished', ['legacy_ids' => [2], '--apply' => true])
            ->expectsOutputToContain('Before: orders 1, order_items 2, rental_bookings 1, order_events 1')
            ->expectsOutputToContain('Removed: order_events 1, order_items 2, rental_bookings 1, orders 1')
            ->expectsOutputToContain('After: orders 0, order_items 0, rental_bookings 0, order_events 0')
            ->doesntExpectOutputToContain('Вигадан')
            ->assertSuccessful();

        $this->assertSame([1, 3], Order::orderBy('legacy_id')->pluck('legacy_id')->all());
        $this->assertSame(2, OrderItem::count());
        $this->assertSame(1, RentalBooking::count());
        $this->assertSame(2, OrderEvent::count());
    }

    public function test_an_order_the_source_still_gives_is_refused(): void
    {
        $this->artisan('orders:prune-vanished', ['legacy_ids' => [2, 3], '--apply' => true])
            ->expectsOutputToContain('the source still gives them: 1, legacy_id: 3')
            ->assertFailed();

        $this->assertSame(3, Order::count());
    }

    public function test_an_id_that_is_not_ours_is_refused(): void
    {
        $this->artisan('orders:prune-vanished', ['legacy_ids' => [2, 99], '--apply' => true])
            ->expectsOutputToContain('not an order of ours: 1, legacy_id: 99')
            ->assertFailed();

        $this->assertSame(3, Order::count());
    }

    public function test_an_order_of_our_own_without_legacy_id_cannot_be_named(): void
    {
        $own = Order::create(['site' => 'prokat', 'customer_id' => Client::first()->id, 'status' => 'request', 'currency' => 'UAH', 'total_amount' => 1, 'discount_amount' => 0, 'shipping_amount' => 0, 'number' => 9999]);

        $this->artisan('orders:prune-vanished', ['legacy_ids' => [0], '--apply' => true])->assertFailed();

        $this->assertNotNull(Order::find($own->id));
        $this->assertSame(4, Order::count());
    }

    public function test_something_else_holding_the_order_refuses_the_whole_run(): void
    {
        DB::table('deposits')->insert($this->depositRow(Order::where('legacy_id', 2)->value('id')));

        $this->artisan('orders:prune-vanished', ['legacy_ids' => [2], '--apply' => true])
            ->expectsOutputToContain('held by deposits: 1 row(s)')
            ->assertFailed();

        $this->assertSame(3, Order::count());
    }

    /** @return array<string, mixed> */
    private function depositRow(int $orderId): array
    {
        $cols = collect(DB::select('show columns from deposits'))->keyBy('Field');
        $row = [];
        foreach ($cols as $name => $c) {
            if ($name === 'id' || ($c->Null === 'YES' && $c->Default === null && $name !== 'order_id') || $c->Extra !== '' && str_contains($c->Extra, 'auto_increment')) {
                continue;
            }
            $row[$name] = match (true) {
                $name === 'order_id' => $orderId,
                str_contains($c->Type, 'int') => 1,
                str_contains($c->Type, 'decimal') => '1.00',
                str_contains($c->Type, 'datetime') || str_contains($c->Type, 'timestamp') => now(),
                default => 'x',
            };
        }

        return $row;
    }
}
