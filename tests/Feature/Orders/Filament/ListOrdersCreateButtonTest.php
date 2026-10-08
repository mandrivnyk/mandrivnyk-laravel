<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\CreateOrder as CreateOrderPage;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Policies\OrderPolicy;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-146-orders-create-button.md: the way from the orders list to the
 * create page (P-86). The proof is the HTML of a real response, not the action
 * object: ListOrders has its own `content()`, and an action the layout does not
 * draw would pass Livewire::test() and still be absent in the browser.
 */
class ListOrdersCreateButtonTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        return User::factory()->fullAccess()->create();
    }

    private function order(): Order
    {
        $client = Client::create(['name' => 'Вхід Клієнт', 'phone' => '+38 (050) 100-20-30', 'phone_key' => '501002030', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    /** The one anchor in the real markup that leads to the create page. */
    private function createLinks(string $html): int
    {
        return preg_match_all('/<a\b[^>]*href="'.preg_quote(OrderResource::getUrl('create'), '/').'"/', $html);
    }

    public function test_the_list_response_carries_a_link_to_the_create_page(): void
    {
        $this->actingAs($this->manager());

        $html = $this->get(OrderResource::getUrl('index'))->assertOk()->getContent();

        $this->assertSame(1, $this->createLinks($html));
    }

    public function test_the_link_is_there_with_an_order_selected_and_the_two_column_screen_is_intact(): void
    {
        $order = $this->order();
        $this->actingAs($this->manager());

        $html = $this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent();

        $this->assertSame(1, $this->createLinks($html));
        $this->assertStringContainsString('fi-orders-screen', $html);
        $this->assertStringContainsString('fi-orders-col-list', $html);
        $this->assertStringContainsString('fi-orders-col-items', $html);
        $this->assertStringContainsString('fi-orders-col-order', $html);
        $this->assertStringContainsString('Вхід Клієнт', $html);
        $this->assertStringContainsString('Позиції', $html);
        $this->assertStringContainsString('Доставка', $html);
    }

    public function test_the_only_header_action_is_create(): void
    {
        $this->actingAs($this->manager());

        $names = collect(Livewire::test(ListOrders::class)->instance()->getCachedHeaderActions())
            ->map(fn ($action) => $action->getName())->all();

        $this->assertSame(['create'], $names);
    }

    public function test_without_the_create_right_the_link_is_not_in_the_response(): void
    {
        Gate::policy(Order::class, OrderPolicyWithoutCreate::class);
        $this->actingAs($this->manager());

        $html = $this->get(OrderResource::getUrl('index'))->assertOk()->getContent();

        $this->assertSame(0, $this->createLinks($html));
        $this->assertStringContainsString('fi-orders-screen', $html);
    }

    public function test_the_link_leads_to_a_page_that_opens(): void
    {
        $this->actingAs($this->manager());

        $html = $this->get(OrderResource::getUrl('index'))->getContent();
        preg_match('/<a\b[^>]*href="('.preg_quote(OrderResource::getUrl('create'), '/').')"/', $html, $m);

        $this->get($m[1])->assertOk();
    }

    public function test_from_the_list_link_to_a_stored_order(): void
    {
        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $product = CatalogueProduct::create(['slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $product->id, 'locale' => 'uk', 'name' => 'Намет']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250, 4 => 1500, 5 => 1700] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
        $this->actingAs($this->manager());

        $html = $this->get(OrderResource::getUrl('index'))->assertOk()->getContent();
        preg_match('/<a\b[^>]*href="('.preg_quote(OrderResource::getUrl('create'), '/').')"/', $html, $m);
        $this->get($m[1])->assertOk();

        $this->assertSame(0, Order::count());
        Livewire::test(CreateOrderPage::class)
            ->fillForm([
                'client_mode' => 'new',
                'new_client_name' => 'Із Кнопки',
                'new_client_phone' => '+38 (050) 777-88-99',
                'shared_from' => '2030-02-05', 'shared_to' => '2030-02-08', 'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('Із Кнопки', Client::find(Order::sole()->customer_id)->name);
    }
}

/** Everything {@see OrderPolicy} allows, except taking an order. */
class OrderPolicyWithoutCreate extends OrderPolicy
{
    public function create(User $user): bool
    {
        return false;
    }
}
