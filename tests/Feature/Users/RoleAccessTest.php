<?php

namespace Tests\Feature\Users;

use App\Enums\UserRole;
use App\Models\User;
use App\Modules\Customers\Filament\Resources\Clients\ClientResource;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Filament\Resources\CatalogueCategories\CatalogueCategoryResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P-67 / ADR 0028: panel access is not enough for personal data. Real HTTP
 * requests, as in AdminAccessTest, because the policy sits behind middleware.
 */
class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    private function client(): Client
    {
        return Client::create(['name' => 'Іван Петренко', 'phone' => '+380671234567', 'phone_key' => '671234567', 'source_site' => 'prokat']);
    }

    private function order(Client $client): Order
    {
        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Returned,
            'channel' => OrderChannel::Site, 'currency' => 'UAH', 'total_amount' => 1750,
            'discount_amount' => 0, 'shipping_amount' => 0, 'legacy_id' => 1,
        ]);
    }

    public function test_a_staff_user_without_a_role_sees_neither_clients_nor_orders(): void
    {
        $client = $this->client();
        $order = $this->order($client);
        $this->actingAs(User::factory()->staff()->create());

        $this->get(ClientResource::getUrl('index'))->assertForbidden();
        $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertForbidden();
        $this->get(OrderResource::getUrl('index'))->assertForbidden();
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertForbidden();
    }

    public function test_the_catalogue_only_role_sees_neither_but_keeps_the_catalogue(): void
    {
        $this->actingAs(User::factory()->staff()->create(['role' => UserRole::CatalogueOnly]));

        $this->get(ClientResource::getUrl('index'))->assertForbidden();
        $this->get(OrderResource::getUrl('index'))->assertForbidden();
        $this->get(CatalogueCategoryResource::getUrl('index'))->assertOk();
    }

    public function test_the_sections_are_hidden_from_navigation_without_the_role(): void
    {
        $this->actingAs(User::factory()->staff()->create());
        $this->assertFalse(ClientResource::canViewAny());
        $this->assertFalse(OrderResource::canViewAny());

        $this->actingAs(User::factory()->fullAccess()->create());
        $this->assertTrue(ClientResource::canViewAny());
        $this->assertTrue(OrderResource::canViewAny());
    }

    public function test_full_access_sees_everything_as_before(): void
    {
        $client = $this->client();
        $order = $this->order($client);
        $this->actingAs(User::factory()->fullAccess()->create());

        $this->get(ClientResource::getUrl('index'))->assertOk();
        $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()->assertSee('Іван Петренко');
        $this->get(OrderResource::getUrl('index'))->assertOk();
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
        $this->get(CatalogueCategoryResource::getUrl('index'))->assertOk();
    }
}
