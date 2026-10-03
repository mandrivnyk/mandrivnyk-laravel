<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Etl\OrderImporter;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Orders\FakeLegacyOrderSource;
use Tests\TestCase;

/**
 * P-85, ADR 0029: `legacy_id IS NULL` means "ours"; only ours may change status.
 * The refusal lives on the operation, so a forged request that skips the
 * screen meets it too.
 */
class OrderTransitionOnlyOursTest extends TestCase
{
    use RefreshDatabase;

    private function order(?int $legacyId, OrderStatus $status = OrderStatus::Returned): Order
    {
        $client = Client::create(['name' => 'Only Ours Client', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => $status, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
            'legacy_id' => $legacyId,
        ]);
    }

    public function test_an_imported_order_refuses_a_transition_at_the_operation(): void
    {
        $order = $this->order(4242);
        $actor = User::factory()->create();

        try {
            (new TransitionOrder)($order, OrderStatus::Processing, $actor, 'forged, no screen');
            $this->fail('the operation must refuse an imported order');
        } catch (ImportedOrderIsReadOnly) {
        }

        $this->assertSame('returned', DB::table('orders')->where('id', $order->id)->value('status'));
        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->count());
    }

    public function test_the_refusal_reads_the_row_not_a_stale_model(): void
    {
        $order = $this->order(null);
        $stale = Order::find($order->id);
        DB::table('orders')->where('id', $order->id)->update(['legacy_id' => 77]);

        $this->expectException(ImportedOrderIsReadOnly::class);
        (new TransitionOrder)($stale, OrderStatus::Paid, User::factory()->create());
    }

    public function test_an_imported_order_refuses_even_the_same_status(): void
    {
        $this->expectException(ImportedOrderIsReadOnly::class);
        (new TransitionOrder)($this->order(4243), OrderStatus::Returned, User::factory()->create());
    }

    public function test_our_own_order_still_changes_status(): void
    {
        $order = $this->order(null, OrderStatus::Request);

        $event = (new TransitionOrder)($order, OrderStatus::Processing, User::factory()->create());

        $this->assertNotNull($event);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
        $this->assertSame(1, OrderEvent::where('order_id', $order->id)->count());
    }

    public function test_the_refusal_says_why_and_until_when(): void
    {
        $message = ImportedOrderIsReadOnly::make()->getMessage();

        $this->assertStringContainsString('копія зі старої адмінки', $message);
        $this->assertStringContainsString('до перемикання лишається системою обліку', $message);
        $this->assertStringContainsString('наступний імпорт', $message);
        $this->assertStringContainsString('Так буде до перемикання', $message);
        $this->assertStringContainsString('Виправити зараз — у старій адмінці', $message);
    }

    public function test_the_import_runs_clean_after_a_refused_transition(): void
    {
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'p85', 'max_quantity' => 5, 'servicing_days' => 1, 'legacy_id' => 10]);
        CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'is_available' => true, 'sort' => 0, 'legacy_id' => 100]);
        $client = Client::create(['name' => 'Тестовий 501', 'source_site' => ClientSource::Prokat]);
        ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => 501]);

        $source = (new FakeLegacyOrderSource)
            ->addOrder(1, 501, total: '100.0000')
            ->addSaleItem(1001, 1, 10, 100, price: '100.0000');

        (new OrderImporter($source))->import();
        $order = Order::where('legacy_id', 1)->firstOrFail();

        try {
            (new TransitionOrder)($order, OrderStatus::Processing, User::factory()->create());
            $this->fail('refusal expected');
        } catch (ImportedOrderIsReadOnly) {
        }

        (new OrderImporter($source))->import();

        $this->assertSame(1, Order::count());
        $this->assertSame(OrderStatus::Returned, $order->fresh()->status);
        $this->assertSame(1, OrderEvent::count(), 'only the import creation event');
    }
}
