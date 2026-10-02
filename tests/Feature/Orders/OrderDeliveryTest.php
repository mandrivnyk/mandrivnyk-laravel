<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter as P;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * docs/tasks/P-70-order-delivery.md: delivery belongs to the order. The point
 * of the tests is the mistake the card fears: showing clients.np_branch as the
 * delivery of an order it does not describe.
 */
class OrderDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_BRANCH = 'Відділення 77: вул. Клієнтська 1';

    private function client(): Client
    {
        return Client::create([
            'name' => 'Іван Петренко', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567',
            'source_site' => 'prokat', 'np_branch' => self::CLIENT_BRANCH, 'city' => 'Харків',
        ]);
    }

    private function order(Client $client, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Returned,
            'channel' => OrderChannel::Site, 'currency' => 'UAH', 'total_amount' => 1750,
            'discount_amount' => 0, 'shipping_amount' => 0, 'legacy_id' => 5001,
        ], $overrides));
    }

    private function card(Order $order): string
    {
        $response = $this->actingAs(User::factory()->fullAccess()->create())
            ->get(OrderResource::getUrl('view', ['record' => $order]));
        $response->assertOk();

        return $response->getContent();
    }

    public function test_the_delivery_columns_exist_nullable_with_the_documented_types(): void
    {
        $columns = collect(Schema::getColumns('orders'))->keyBy('name');
        $expected = [
            'delivery_method' => 'varchar(16)', 'delivery_city' => 'varchar(255)',
            'delivery_branch_name' => 'varchar(255)', 'delivery_branch_address' => 'varchar(500)',
            'delivery_address' => 'varchar(500)',
        ];
        foreach ($expected as $name => $type) {
            $this->assertTrue($columns->has($name), $name);
            $this->assertTrue($columns[$name]['nullable'], "$name nullable");
            $this->assertSame($type, $columns[$name]['type'], $name);
            $this->assertContains($columns[$name]['default'], [null, 'NULL'], "$name has no default");
        }
        $this->assertSame([], array_values(array_filter(
            Schema::getForeignKeys('orders'),
            fn ($fk) => array_intersect($fk['columns'], array_keys($expected)) !== [],
        )), 'no delivery column references a directory');
    }

    public function test_a_new_order_has_every_delivery_field_empty(): void
    {
        $order = $this->order($this->client())->fresh();

        foreach (['delivery_method', 'delivery_city', 'delivery_branch_name', 'delivery_branch_address', 'delivery_address'] as $c) {
            $this->assertNull($order->{$c}, $c);
        }
    }

    public function test_the_method_is_cast_to_the_php_enum(): void
    {
        $order = $this->order($this->client(), ['delivery_method' => 'nova_poshta'])->fresh();

        $this->assertSame(DeliveryMethod::NovaPoshtaBranch, $order->delivery_method);
    }

    public function test_an_empty_delivery_of_a_migrated_order_says_it_in_words_and_not_pickup(): void
    {
        $html = $this->card($this->order($this->client()));

        $this->assertStringContainsString(P::DELIVERY_NOT_STORED, $html);
        $this->assertSame('у легасі не зберігалося', P::DELIVERY_NOT_STORED);
        $this->assertStringContainsString(P::DELIVERY_NOT_STORED_HINT, $html);
        $this->assertStringNotContainsString('Самовивіз', $html);
    }

    public function test_an_empty_delivery_of_a_live_order_does_not_blame_legacy(): void
    {
        $html = $this->card($this->order($this->client(), ['legacy_id' => null]));

        $this->assertStringContainsString(P::DELIVERY_NOT_RECORDED, $html);
        $this->assertStringNotContainsString(P::DELIVERY_NOT_STORED, $html);
    }

    public function test_the_clients_branch_never_appears_on_an_order_without_delivery(): void
    {
        $html = $this->card($this->order($this->client()));

        $this->assertStringNotContainsString(self::CLIENT_BRANCH, $html);
        $this->assertStringNotContainsString('Відділення 77', $html);
        $this->assertStringNotContainsString('Харків', $html);
    }

    public function test_the_card_shows_the_orders_own_delivery_and_not_the_clients(): void
    {
        $client = $this->client();
        $order = $this->order($client, [
            'delivery_method' => DeliveryMethod::NovaPoshtaBranch,
            'delivery_city' => 'Львів',
            'delivery_branch_name' => 'Відділення №12',
            'delivery_branch_address' => 'вул. Замкова 3',
        ]);

        $html = $this->card($order);

        $this->assertStringContainsString('Відділення Нової Пошти', $html);
        $this->assertStringContainsString('Львів', $html);
        $this->assertStringContainsString('Відділення №12', $html);
        $this->assertStringContainsString('вул. Замкова 3', $html);
        $this->assertStringNotContainsString(P::DELIVERY_NOT_STORED, $html);
        $this->assertStringNotContainsString(self::CLIENT_BRANCH, $html);
    }

    public function test_changing_the_clients_branch_does_not_move_an_orders_delivery(): void
    {
        $client = $this->client();
        $order = $this->order($client, ['delivery_branch_name' => 'Відділення №12']);

        $client->update(['np_branch' => 'Відділення 999 — наступне замовлення']);

        $html = $this->card($order->fresh());
        $this->assertStringContainsString('Відділення №12', $html);
        $this->assertStringNotContainsString('Відділення 999', $html);
    }

    public function test_pickup_is_explicit_and_is_not_the_same_as_empty(): void
    {
        $html = $this->card($this->order($this->client(), ['delivery_method' => DeliveryMethod::Pickup]));

        $this->assertStringContainsString('Самовивіз', $html);
        $this->assertStringNotContainsString(P::DELIVERY_NOT_STORED, $html);
    }

    public function test_no_code_branch_of_the_delivery_reads_the_client(): void
    {
        $method = new ReflectionMethod(P::class, 'delivery');
        $lines = array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
        $code = implode('', $lines);
        $code = preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $code);

        $blade = file_get_contents(resource_path('views/filament/orders/delivery.blade.php'));
        $blade = preg_replace('/\{\{--.*?--\}\}/s', '', $blade);

        $model = preg_replace('~/\*.*?\*/~s', '', file_get_contents((new \ReflectionClass(DeliveryMethod::class))->getFileName()));

        foreach (['presenter delivery()' => $code, 'delivery.blade.php' => $blade, 'DeliveryMethod' => $model] as $where => $source) {
            $this->assertDoesNotMatchRegularExpression('/np_branch|customer|client/i', $source, "$where must not touch the client");
        }
    }

    public function test_the_delivery_migration_does_not_touch_the_clients_table(): void
    {
        $source = file_get_contents(database_path('migrations/2026_10_02_000002_add_delivery_to_orders.php'));
        $source = preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $source);

        $this->assertDoesNotMatchRegularExpression('/clients|np_branch|DB::/', $source);
    }
}
