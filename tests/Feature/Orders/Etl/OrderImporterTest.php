<?php

namespace Tests\Feature\Orders\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Enums\OrderItemVariantRole;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Etl\OrderImporter;
use App\Modules\Orders\Etl\OrdersImportBlocked;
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
 * P-59, docs/tasks/P-59-orders-etl.md. All data here is invented.
 */
class OrderImporterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
    }

    private function seedReference(): void
    {
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        foreach ([[10, 100], [11, 110]] as [$productLegacy, $skuLegacy]) {
            $product = CatalogueProduct::create(['slug' => "p59-{$productLegacy}", 'servicing_days' => 1, 'legacy_id' => $productLegacy]);
            CatalogueProductVariant::create(['catalogue_product_id' => $product->id, 'condition' => 'new', 'is_available' => true, 'sort' => 0, 'legacy_id' => $skuLegacy]);
        }
        foreach ([501, 502] as $contact) {
            $client = Client::create(['name' => "Тестовий {$contact}", 'source_site' => ClientSource::Prokat]);
            ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => $contact]);
        }
    }

    private function source(): FakeLegacyOrderSource
    {
        return (new FakeLegacyOrderSource)
            // order 1: one V2 rental with a known deposit, one with legacy 0, one sale line, a discount
            ->addOrder(1, 501, total: '1050.0000', discount: '50.0000', comment: 'Тест коментар')
            ->addRentalItem(1001, 1, 9001, 10, 100, price: '500.0000', deposit: '800.0000')
            ->addRentalItem(1002, 1, 9002, 11, 110, price: '500.0000', deposit: '0.0000')
            ->addSaleItem(1003, 1, 10, 100, price: '100.0000')
            // order 2: a V1 row, backend channel
            ->addOrder(2, 502, total: '300.0000', salesChannel: 'backend:')
            ->addRentalItem(1004, 2, 9003, 10, 100, price: '300.0000', deposit: '0.0000', v1: true)
            // order 3: sale only
            ->addOrder(3, 501, total: '100.0000')
            ->addSaleItem(1005, 3, 11, 110, price: '100.0000');
    }

    private function run_(FakeLegacyOrderSource $source)
    {
        return (new OrderImporter($source))->import();
    }

    public function test_every_order_is_returned_with_one_creation_event_without_actor(): void
    {
        $this->run_($this->source());

        $this->assertSame(3, Order::count());
        $this->assertSame(3, Order::where('status', OrderStatus::Returned->value)->count());
        $this->assertSame(3, OrderEvent::count());
        $this->assertSame(0, OrderEvent::whereNotNull('actor_id')->count());
        $this->assertSame(0, OrderEvent::whereNotNull('from_status')->count());
        $event = OrderEvent::whereHas('order', fn ($q) => $q->where('legacy_id', 1))->first();
        $this->assertSame('2024-05-01 10:00:00', $event->occurred_at->format('Y-m-d H:i:s'));
    }

    public function test_the_deposit_is_null_unless_legacy_states_a_sum(): void
    {
        $this->run_($this->source());

        $this->assertSame('800.00', RentalBooking::where('legacy_id', 9001)->first()->deposit_amount);
        $this->assertNull(RentalBooking::where('legacy_id', 9002)->first()->deposit_amount, 'legacy 0 means "inherit", not "none"');
        $this->assertNull(RentalBooking::where('legacy_id', 9003)->first()->deposit_amount, 'V1 is unknown');
        $this->assertSame(0, RentalBooking::where('deposit_amount', 0)->count());
    }

    public function test_a_v1_row_with_a_stored_number_is_still_unknown(): void
    {
        $source = $this->source()->changeItem(1004, 'deposit_price', '700.0000');

        $this->run_($source);

        $this->assertNull(RentalBooking::where('legacy_id', 9003)->first()->deposit_amount);
    }

    public function test_the_discount_is_a_number_and_its_reason_stays_empty(): void
    {
        $this->run_($this->source());

        $order = Order::where('legacy_id', 1)->first();
        $this->assertSame('50.0000', $order->discount_amount);
        $this->assertNull($order->discount_reason);
        $this->assertSame(0, Order::whereNotNull('discount_reason')->count());
    }

    public function test_the_item_price_is_legacys_own_and_bookings_use_the_one_location(): void
    {
        $this->run_($this->source());

        $item = OrderItem::where('legacy_id', 1001)->first();
        $this->assertSame('500.0000', $item->unit_price);
        $this->assertSame('500.0000', $item->total_price);
        $this->assertSame('rental', $item->kind->value);
        $this->assertSame(RentalBooking::where('legacy_id', 9001)->value('id'), $item->rental_booking_id);
        $this->assertSame('sale', OrderItem::where('legacy_id', 1003)->first()->kind->value);
        $this->assertNull(OrderItem::where('legacy_id', 1003)->first()->rental_booking_id);

        $locationId = Location::value('id');
        $this->assertSame(3, RentalBooking::where('pickup_location_id', $locationId)->where('return_location_id', $locationId)->count());
        $this->assertSame('returned', RentalBooking::first()->status->value);
    }

    public function test_the_client_comes_through_the_prokat_origin_link(): void
    {
        $this->run_($this->source());

        $clientId = ClientLegacyLink::where('source', 'prokat')->where('legacy_contact_id', 502)->value('client_id');
        $this->assertSame($clientId, Order::where('legacy_id', 2)->value('customer_id'));
    }

    public function test_channel_follows_the_legacy_sales_channel(): void
    {
        $this->run_($this->source());

        $this->assertSame('site', Order::where('legacy_id', 1)->first()->channel->value);
        $this->assertSame('phone', Order::where('legacy_id', 2)->first()->channel->value);
        $this->assertSame('phone', RentalBooking::where('legacy_id', 9003)->first()->channel);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $first = $this->run_($this->source());
        $this->assertSame(3, $first->ordersCreated);
        $before = [
            'orders' => DB::table('orders')->orderBy('id')->get()->toArray(),
            'items' => DB::table('order_items')->orderBy('id')->get()->toArray(),
            'bookings' => DB::table('rental_bookings')->orderBy('id')->get()->toArray(),
            'events' => DB::table('order_events')->orderBy('id')->get()->toArray(),
        ];

        $second = $this->run_($this->source());

        $this->assertSame(0, $second->ordersCreated + $second->itemsCreated + $second->bookingsCreated + $second->eventsCreated);
        $this->assertSame(0, $second->ordersUpdated + $second->itemsUpdated + $second->bookingsUpdated + $second->eventsUpdated);
        $this->assertSame(3, $second->ordersUnchanged);
        $this->assertSame(5, $second->itemsUnchanged);
        $this->assertSame(3, $second->bookingsUnchanged);
        $this->assertSame(3, $second->eventsUnchanged);
        $this->assertEquals($before['orders'], DB::table('orders')->orderBy('id')->get()->toArray());
        $this->assertEquals($before['items'], DB::table('order_items')->orderBy('id')->get()->toArray());
        $this->assertEquals($before['bookings'], DB::table('rental_bookings')->orderBy('id')->get()->toArray());
        $this->assertEquals($before['events'], DB::table('order_events')->orderBy('id')->get()->toArray());
    }

    public function test_a_changed_legacy_value_updates_the_same_row_instead_of_adding_one(): void
    {
        $this->run_($this->source());
        $id = Order::where('legacy_id', 3)->value('id');

        $summary = $this->run_($this->source()->changeOrder(3, 'total', '120.0000'));

        $this->assertSame(1, $summary->ordersUpdated);
        $this->assertSame(3, Order::count());
        $this->assertSame($id, Order::where('legacy_id', 3)->value('id'));
        $this->assertSame('120.0000', Order::where('legacy_id', 3)->first()->total_amount);
    }

    public function test_an_order_without_a_client_stops_the_run_and_names_it_and_writes_nothing(): void
    {
        $source = $this->source()->addOrder(7, 999)->addSaleItem(1100, 7, 10, 100);

        try {
            $this->run_($source);
            $this->fail('expected OrdersImportBlocked');
        } catch (OrdersImportBlocked $e) {
            $this->assertSame([7], $e->ordersWithoutClient);
        }

        $this->assertSame(0, Order::count());
        $this->assertSame(0, RentalBooking::count());
    }

    public function test_an_order_with_no_contact_at_all_is_also_named(): void
    {
        $source = $this->source()->addOrder(8, null)->addSaleItem(1101, 8, 10, 100);

        try {
            $this->run_($source);
            $this->fail('expected OrdersImportBlocked');
        } catch (OrdersImportBlocked $e) {
            $this->assertSame([8], $e->ordersWithoutClient);
        }
    }

    public function test_an_item_missing_from_the_catalogue_is_kept_with_empty_keys_and_its_name(): void
    {
        $source = $this->source()
            ->addRentalItem(1200, 1, 9200, 10, 999, name: 'Зниклий намет')
            ->addSaleItem(1201, 3, 77, 999, name: 'Зниклий товар');

        $summary = $this->run_($source);

        $rental = OrderItem::where('legacy_id', 1200)->first();
        $this->assertNull($rental->catalogue_product_id);
        $this->assertNull($rental->catalogue_product_variant_id);
        $this->assertSame('Зниклий намет', $rental->name_snapshot);
        $this->assertNull(RentalBooking::find($rental->rental_booking_id)->catalogue_product_id);

        $sale = OrderItem::where('legacy_id', 1201)->first();
        $this->assertNull($sale->catalogue_product_id);
        $this->assertSame('Зниклий товар', $sale->name_snapshot);

        $this->assertSame(1, $summary->itemsWithoutCatalogueRental);
        $this->assertSame(1, $summary->itemsWithoutCatalogueSale);
        $this->assertSame(2, $summary->ordersWithoutCatalogueItems);
        $this->assertSame(7, OrderItem::count());
        $this->assertSame(0, OrderItem::where('legacy_id', 1001)->whereNull('catalogue_product_id')->count());
    }

    public function test_a_sku_that_belongs_to_another_product_gets_both_keys_empty(): void
    {
        $this->run_($this->source()->addRentalItem(1300, 1, 9300, 11, 100));

        $item = OrderItem::where('legacy_id', 1300)->first();
        $this->assertNull($item->catalogue_product_id);
        $this->assertNull($item->catalogue_product_variant_id);
    }

    /**
     * P-472: the five lines of legacy order 129. The product the line names is
     * not in our catalogue, the SKU is — the article is believed and the
     * product is taken from the variant. The name stays empty: it was never
     * stored, and a snapshot dated backwards would be a forgery.
     */
    public function test_a_sku_we_have_is_believed_when_the_named_product_is_not_ours(): void
    {
        $source = $this->source()->addRentalItem(1400, 1, 9400, 77, 100, name: '')->addSaleItem(1401, 3, 78, 110, name: '');
        $this->run_($source);

        $rental = OrderItem::where('legacy_id', 1400)->first();
        $this->assertSame(CatalogueProduct::where('legacy_id', 10)->value('id'), $rental->catalogue_product_id);
        $this->assertSame(CatalogueProductVariant::where('legacy_id', 100)->value('id'), $rental->catalogue_product_variant_id);
        $this->assertSame(CatalogueProduct::where('legacy_id', 10)->value('id'), RentalBooking::find($rental->rental_booking_id)->catalogue_product_id);
        $this->assertSame('', (string) $rental->name_snapshot);

        $sale = OrderItem::where('legacy_id', 1401)->first();
        $this->assertSame(CatalogueProduct::where('legacy_id', 11)->value('id'), $sale->catalogue_product_id);
        $this->assertSame(CatalogueProductVariant::where('legacy_id', 110)->value('id'), $sale->catalogue_product_variant_id);
    }

    /**
     * P-542: the import writes what the link means. The fixture's variants are NEW and one is made USED here: a rental on a
     * new variant is a wish, a rental on a used one is the piece (the 3 611 of the real history), a sale is the piece, and
     * a line bound to nothing has no role. A second run changes nothing.
     */
    public function test_the_import_says_what_each_link_means(): void
    {
        CatalogueProductVariant::where('legacy_id', 110)->update(['condition' => 'used']);
        $source = $this->source()->addSaleItem(1403, 3, 10, 100, price: '100.0000')->addRentalItem(1404, 1, 9404, 10, 999);
        $this->run_($source);

        $role = fn (int $legacy) => OrderItem::where('legacy_id', $legacy)->first()->variant_role;
        $this->assertSame(OrderItemVariantRole::Wish, $role(1001), 'rental on a new variant');
        $this->assertSame(OrderItemVariantRole::Piece, $role(1002), 'rental on a used variant');
        $this->assertSame(OrderItemVariantRole::Piece, $role(1403), 'sale of a new variant');
        $this->assertSame(OrderItemVariantRole::Piece, $role(1005), 'sale of a used variant');
        $this->assertNull($role(1404), 'a line bound to no variant has no role');

        $second = $this->run_($source);
        $this->assertSame(0, $second->itemsUpdated);
    }

    /** P-472: a sku we do not have binds nothing, whatever `product_id` says. */
    public function test_a_known_product_does_not_save_a_line_whose_sku_is_not_ours(): void
    {
        $this->run_($this->source()->addSaleItem(1402, 3, 10, 999));

        $item = OrderItem::where('legacy_id', 1402)->first();
        $this->assertNull($item->catalogue_product_id);
        $this->assertNull($item->catalogue_product_variant_id);
    }

    public function test_a_second_run_with_unlinked_items_changes_nothing(): void
    {
        $source = $this->source()->addRentalItem(1200, 1, 9200, 10, 999)->addSaleItem(1201, 3, 77, 999);
        $this->run_($source);
        $second = $this->run_($source);

        $this->assertSame(0, $second->itemsCreated + $second->itemsUpdated + $second->bookingsCreated + $second->bookingsUpdated);
        $this->assertSame(7, OrderItem::count());
    }

    public function test_an_unknown_sales_channel_is_not_guessed(): void
    {
        $source = $this->source()->changeOrder(1, 'sales_channel', 'something:else');

        try {
            $this->run_($source);
            $this->fail('expected OrdersImportBlocked');
        } catch (OrdersImportBlocked $e) {
            $this->assertSame([1], $e->unknownChannel);
        }
    }

    public function test_two_customer_locations_stop_the_run(): void
    {
        Location::create(['code' => 'second', 'name' => 'Друга', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('exactly one `customer` location');

        $this->run_($this->source());
    }

    public function test_a_row_that_left_the_selection_is_counted_and_not_deleted(): void
    {
        $this->run_($this->source());
        $without = (new FakeLegacyOrderSource)
            ->addOrder(3, 501, total: '100.0000')->addSaleItem(1005, 3, 11, 110, price: '100.0000');

        $summary = $this->run_($without);

        $this->assertSame(2, $summary->staleOrders);
        $this->assertSame(4, $summary->staleItems);
        $this->assertSame(3, $summary->staleBookings);
        $this->assertSame(3, Order::count());
    }
}
