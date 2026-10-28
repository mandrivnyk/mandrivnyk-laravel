<?php

namespace Tests\Feature\Orders\Etl;

use App\Models\User;
use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\LeaveOrderNote;
use App\Modules\Orders\Etl\OrderImporter;
use App\Modules\Orders\Etl\OrderReconciler;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesDepositFixtures;
use Tests\Support\Orders\FakeLegacyOrderSource;
use Tests\TestCase;

/**
 * P-167. A row the ETL does not own (`legacy_id IS NULL`, ADR 0029) is not what
 * `orders:verify` asks legacy about. Two orders made through the real action
 * (one for a new client, one for a migrated client) sit beside the migrated ones.
 *
 * The two halves are one proof: the first test says the own rows turn nothing
 * red, the provider says the checks are still alive with those rows present
 * (a narrowing that only switched the signal off would pass the first alone).
 */
class OrderReconcilerOwnRowsTest extends TestCase
{
    use MakesDepositFixtures;
    use RefreshDatabase;

    private FakeLegacyOrderSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->depositLocation();
        $legacyProduct = CatalogueProduct::create(['slug' => 'p167-10', 'servicing_days' => 1, 'legacy_id' => 10]);
        CatalogueProductVariant::create(['catalogue_product_id' => $legacyProduct->id, 'condition' => 'new', 'is_available' => true, 'sort' => 0, 'legacy_id' => 100]);
        foreach ([501, 502] as $contact) {
            $client = Client::create(['name' => "Тестовий {$contact}", 'source_site' => ClientSource::Prokat]);
            ClientLegacyLink::create(['client_id' => $client->id, 'source' => ClientSource::Prokat, 'legacy_contact_id' => $contact]);
        }

        $this->source = (new FakeLegacyOrderSource)
            ->addOrder(1, 501, total: '1050.0000', discount: '50.0000', comment: 'Нотатка')
            ->addRentalItem(1001, 1, 9001, 10, 100, price: '500.0000', deposit: '800.0000')
            ->addRentalItem(1002, 1, 9002, 10, 100, price: '500.0000')
            ->addSaleItem(1003, 1, 10, 100, price: '100.0000')
            ->addOrder(2, 502, total: '300.0000')
            ->addRentalItem(1004, 2, 9003, 10, 100, price: '300.0000', v1: true)
            ->addExcluded(4);
        (new OrderImporter($this->source))->import();
    }

    /** One order for a brand-new client and one for the migrated client 501, both through the screen's own action. */
    private function addOwnOrders(): void
    {
        $manager = User::factory()->fullAccess()->create();
        $product = $this->depositProduct('p167-own', ['used' => 3800]);
        $line = [['product_id' => $product->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 2]];

        (new CreateOrder)($manager, null, ['name' => 'Новий власний', 'phone' => '+38 (067) 123-45-67'], $line);
        $migratedClient = ClientLegacyLink::where('legacy_contact_id', 501)->value('client_id');
        (new CreateOrder)($manager, (int) $migratedClient, null, $line);
    }

    /** @return list<string> labels of red checks, the numbers cut off */
    private function red(): array
    {
        $report = (new OrderReconciler($this->source))->run();

        return collect(preg_grep('/^\[MISMATCH\]/u', $report->lines))
            ->map(fn (string $l) => preg_replace('/: legacy=.*$/u', '', $l))->values()->all();
    }

    public function test_own_orders_with_items_bookings_events_and_a_client_make_no_check_red(): void
    {
        $this->assertSame([], $this->red(), 'the premise: the fixture is green before the own rows');

        $this->addOwnOrders();

        $this->assertSame(2, DB::table('orders')->whereNull('legacy_id')->count(), 'the premise: two own orders');
        $this->assertGreaterThan(0, DB::table('order_events')->whereNotNull('actor_id')->count(), 'the premise: an own event with an actor');
        $this->assertGreaterThan(0, DB::table('order_items')->whereNull('legacy_id')->whereNull('catalogue_product_variant_id')->count(), 'the premise: an own item with one key empty');
        $this->assertSame(1, DB::table('clients')->whereNotExists(fn ($q) => $q->selectRaw(1)->from('client_legacy_links as l')->whereColumn('l.client_id', 'clients.id'))->count(), 'the premise: a client without a link');

        $report = (new OrderReconciler($this->source))->run();
        $this->assertSame([], $this->red(), implode("\n", $report->lines));
        $this->assertTrue($report->ok);
        $this->assertStringContainsString('замовлень (COUNT): legacy=2 app=2', implode("\n", $report->lines));
    }

    /** P-222: a manager's note on a MIGRATED order is ours (no legacy_id); it is in no count and no mismatch. */
    private function addNoteOnMigratedOrder(): void
    {
        $order = Order::where('legacy_id', 1)->sole();
        (new LeaveOrderNote)($order, User::factory()->fullAccess()->create(), 'клієнт подзвонить у пʼятницю');
    }

    public function test_our_note_on_a_migrated_order_makes_no_check_red(): void
    {
        $this->assertSame([], $this->red(), 'the premise: green before the note');
        $before = DB::table('order_events')->whereIn('order_id', DB::table('orders')->whereNotNull('legacy_id')->select('id'))->count();

        $this->addNoteOnMigratedOrder();

        $this->assertSame($before + 1, DB::table('order_events')->whereIn('order_id', DB::table('orders')->whereNotNull('legacy_id')->select('id'))->count(), 'the premise: the note sits on a migrated order');
        $this->assertSame(1, DB::table('order_events')->whereNull('legacy_id')->whereNotNull('actor_id')->count(), 'the premise: it is ours');
        $report = (new OrderReconciler($this->source))->run();
        $this->assertSame([], $this->red(), implode("\n", $report->lines));
        $this->assertTrue($report->ok);
    }

    public function test_a_lost_migrated_event_is_still_red_when_our_note_sits_beside_it(): void
    {
        $this->addNoteOnMigratedOrder();
        $this->assertSame([], $this->red(), 'the premise: green with the note');

        $this->assertSame(1, DB::table('order_events')->where('order_id', DB::table('orders')->where('legacy_id', 2)->value('id'))->whereNotNull('legacy_id')->limit(1)->delete());

        $this->assertNotSame([], $this->red(), 'the note must not hide the missing migrated event');
        $this->assertTrue(collect($this->red())->contains(fn (string $l) => str_starts_with($l, '[MISMATCH] подій усього')));
    }

    /**
     * The narrowing did not switch anything off: with own orders present, a migrated row changed by hand still
     * turns its check red. One entry per family of checks.
     *
     * @return array<string, array{0: \Closure, 1: string}>
     */
    public static function divergences(): array
    {
        $order = fn () => DB::table('orders')->where('legacy_id', 1);
        $orderId = fn () => $order()->value('id');

        return [
            'total drifts' => [fn () => $order()->update(['total_amount' => '1049.0000']), 'сума total_amount'],
            'status' => [fn () => $order()->update(['status' => 'paid']), 'замовлень не в статусі returned'],
            'currency' => [fn () => $order()->update(['currency' => 'USD']), 'валюта: замовлень не в UAH'],
            'discount reason' => [fn () => $order()->update(['discount_reason' => 'manual']), 'замовлень із discount_reason'],
            'comment length' => [fn () => $order()->update(['comment' => 'Нотатка довша']), 'сума довжин коментарів'],
            'customer' => [fn () => $order()->update(['customer_id' => DB::table('orders')->where('legacy_id', 2)->value('customer_id')]), 'замовлень, де клієнт не той'],
            'order lost' => [function () use ($orderId) {
                $id = $orderId();
                DB::table('order_events')->where('order_id', $id)->delete();
                DB::table('order_items')->where('order_id', $id)->delete();
                DB::table('orders')->where('id', $id)->delete();
            }, 'замовлень (COUNT)'],
            'item lost' => [fn () => DB::table('order_items')->where('legacy_id', 1003)->delete(), 'позицій замовлень (COUNT)'],
            'item name length' => [fn () => DB::table('order_items')->where('legacy_id', 1003)->update(['name_snapshot' => 'Довша назва']), 'сума довжин назв позицій'],
            'item sum' => [fn () => DB::table('order_items')->where('legacy_id', 1003)->update(['total_price' => '101.0000']), 'сума позицій'],
            'item loses one key' => [fn () => DB::table('order_items')->where('legacy_id', 1003)->update(['catalogue_product_variant_id' => null]), 'позицій, де порожній лише один із двох ключів'],
            'order without items' => [fn () => DB::table('order_items')->where('order_id', DB::table('orders')->where('legacy_id', 2)->value('id'))->delete(), 'замовлень без позицій'],
            'stray own item inside a migrated order' => [function () use ($orderId) {
                $keep = DB::table('order_items')->where('legacy_id', 1003)->first();
                DB::table('order_items')->insert(['order_id' => $orderId(), 'catalogue_product_id' => $keep->catalogue_product_id, 'catalogue_product_variant_id' => $keep->catalogue_product_variant_id, 'kind' => 'sale', 'name_snapshot' => 'x', 'unit_price' => 1, 'quantity' => 1, 'total_price' => 1, 'legacy_id' => null]);
            }, 'позицій замовлень (COUNT)'],
            'event with an actor' => [fn () => DB::table('order_events')->where('order_id', $orderId())->update(['actor_id' => User::factory()->create()->id]), 'подій з актором'],
            'event lost its legacy_id' => [fn () => DB::table('order_events')->where('order_id', $orderId())->update(['legacy_id' => null]), 'подій без legacy_id'],
            'event lost' => [fn () => DB::table('order_events')->where('order_id', $orderId())->delete(), 'подій усього'],
            'create event lost' => [fn () => DB::table('order_events')->where('order_id', $orderId())->where('type', 'create')->delete(), 'замовлень без події створення'],
        ];
    }

    #[DataProvider('divergences')]
    public function test_a_divergence_in_a_migrated_row_is_still_red_with_own_orders_present(\Closure $break, string $label): void
    {
        $this->addOwnOrders();
        $this->assertSame([], $this->red(), 'the premise: green with own rows before the break');

        $break();

        $this->assertTrue(
            collect($this->red())->contains(fn (string $l) => str_starts_with($l, "[MISMATCH] {$label}")),
            "expected a red check starting with '{$label}', got: ".implode(' | ', $this->red()),
        );
    }
}
