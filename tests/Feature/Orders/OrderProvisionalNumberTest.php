<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\CreateOrder as CreateOrderPage;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-217-own-order-has-no-number.md: an order made in the admin gets a
 * provisional number from a range legacy cannot reach, and the screen says in
 * words that it is provisional. Migrated numbers are not touched.
 */
class OrderProvisionalNumberTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private CatalogueProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);

        $this->product = CatalogueProduct::create(['slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $this->product->id, 'locale' => 'uk', 'name' => 'Намет']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $this->product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 3, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    private function migrated(int $legacyId): Order
    {
        $client = Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Returned, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => 1750, 'discount_amount' => 0, 'shipping_amount' => 0,
            'legacy_id' => $legacyId, 'number' => $legacyId,
        ]);
    }

    /** The real create screen, filled and submitted. */
    private function createInAdmin(): Order
    {
        $before = Order::query()->max('id');

        Livewire::test(CreateOrderPage::class)->fillForm([
            'client_mode' => 'new', 'new_client_name' => 'Новий', 'new_client_phone' => '+38 (050) 111-22-33',
            'shared_from' => '2030-02-05', 'shared_to' => '2030-02-07', 'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ])->call('create')->assertHasNoFormErrors();

        return Order::query()->where('id', '>', $before ?? 0)->sole();
    }

    private function legacyChecksum(): string
    {
        $row = DB::selectOne('select count(*) c, count(distinct number) d, sum(number) s, sum(crc32(number)) k from orders where legacy_id is not null');

        return "$row->c|$row->d|$row->s|$row->k";
    }

    public function test_an_order_created_in_the_admin_has_a_number_from_the_range_legacy_cannot_reach(): void
    {
        foreach ([2047, 1500, 3] as $legacyId) {
            $this->migrated($legacyId);
        }

        $first = $this->createInAdmin();
        $second = $this->createInAdmin();

        $this->assertSame(100000, $first->number, 'not 2048: legacy issues 2048 itself');
        $this->assertSame(100001, $second->number);
        $this->assertNull($first->legacy_id);
        $this->assertNotSame($first->id, $first->number, 'a number is not the id (P-98)');
        $this->assertSame(OrderNumber::PROVISIONAL_FROM, $first->number);
    }

    public function test_the_range_starts_above_everything_legacy_has_issued_and_far_from_it(): void
    {
        // Legacy shop_order: 2 047 rows, ids 1..2047, at most 565 a year (measured 2026-10-11).
        $this->assertGreaterThan(2047, OrderNumber::PROVISIONAL_FROM);
        $this->assertGreaterThan(150 * 565, OrderNumber::PROVISIONAL_FROM - 2047, 'more than 150 years at the busiest year there was');
    }

    public function test_the_numbers_of_migrated_orders_are_the_same_after_orders_are_created(): void
    {
        foreach ([2047, 2046, 1500, 3, 1] as $legacyId) {
            $this->migrated($legacyId);
        }
        $before = $this->legacyChecksum();

        $this->createInAdmin();
        $this->createInAdmin();

        $this->assertSame($before, $this->legacyChecksum());
        $this->assertSame(0, Order::query()->whereNotNull('legacy_id')->whereColumn('number', '!=', 'legacy_id')->count());
        $this->assertSame(2, Order::query()->whereNull('legacy_id')->whereNotNull('number')->count());
    }

    public function test_the_unique_index_still_fails_loudly(): void
    {
        $order = $this->createInAdmin();

        $this->expectException(QueryException::class);
        $this->migrated($order->number);
    }

    public function test_a_provisional_number_is_called_provisional_in_the_body_of_the_list_and_the_card(): void
    {
        $this->migrated(2047);
        $order = $this->createInAdmin();
        // P-243: the "created" notice now names the order, so it would be a second mention on the list page; this test counts the rows.
        session()->forget('filament.notifications');

        $list = $this->get(OrderResource::getUrl('index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/100000\s*\(провізорний\)/u', $list);
        $this->assertStringNotContainsString('#100100000', $list, 'P-370: no prefix on a provisional number');
        $this->assertStringContainsString('(провізорний)', $list);
        $this->assertSame(1, substr_count($list, '(провізорний)'), 'only the order of ours is marked, not the migrated one');
        $this->assertStringContainsString('#1002047', $list);

        $card = $this->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-order-heading-number>\s*Замовлення 100000 \(провізорний\)\s*</', $card);
        $this->assertStringContainsString(e(OrderCardPresenter::NUMBER_PROVISIONAL_NOTE), $card);
        $this->assertStringNotContainsString('<dt>Номер</dt>', $card, 'P-240: the number is in the title only');
        $this->assertStringContainsString('зміниться при перемиканні', $card);

        $view = $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk();
        $view->assertSee('провізорний номер');
    }

    public function test_a_migrated_order_is_not_called_provisional_on_its_card(): void
    {
        $migrated = $this->migrated(2047);

        $card = $this->get(OrderResource::getUrl('index').'?order='.$migrated->id)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-order-heading-number>\s*Замовлення #1002047\s*</', $card);
        $this->assertStringNotContainsString('<dt>Номер</dt>', $card);
        $this->assertStringNotContainsString('провізорний', $card);
    }
}
