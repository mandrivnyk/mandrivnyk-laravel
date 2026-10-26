<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalTariff;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use ReflectionClass;
use Tests\TestCase;

/**
 * docs/tasks/P-100-provisional-numbers.md: the model issues no number, and an
 * order that has none (the four made by hand before P-217) says why on screen;
 * everything else about the order works; migrated numbers and search are as before.
 *
 * P-217 changed what {@see CreateOrder} does: it now gives a provisional number
 * (see OrderProvisionalNumberTest). The tests here that used it as "an order
 * without a number" use {@see self::bare()} instead, which is the same thing the
 * four hand-made orders are.
 */
class OrderWithoutNumberTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private CatalogueProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();

        $this->product = CatalogueProduct::create(['slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 1]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $this->product->id, 'locale' => 'uk', 'name' => 'Намет tent']);
        $tariff = RentalTariff::create(['catalogue_product_id' => $this->product->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 3, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    private function client(): Client
    {
        return Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);
    }

    private function ours(): Order
    {
        $line = ['product_id' => $this->product->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-07', 'quantity' => 1];

        return (new CreateOrder)($this->manager, $this->client()->id, null, [$line])->order->fresh();
    }

    /** An order with no number: what the four made by hand before P-217 are. */
    private function bare(): Order
    {
        return Order::create([
            'site' => 'prokat', 'customer_id' => $this->client()->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => 0, 'discount_amount' => 0, 'shipping_amount' => 0,
        ])->fresh();
    }

    private function migrated(int $legacyId, int $id): Order
    {
        $order = new Order([
            'site' => 'prokat', 'customer_id' => $this->client()->id, 'status' => OrderStatus::Returned, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => 1750, 'discount_amount' => 0, 'shipping_amount' => 0,
            'legacy_id' => $legacyId, 'number' => $legacyId,
        ]);
        $order->id = $id;
        $order->save();

        return $order;
    }

    public function test_the_model_alone_issues_no_number(): void
    {
        $order = $this->bare();

        $this->assertNull($order->number);
        $this->assertNull(DB::table('orders')->where('id', $order->id)->value('number'));
        $this->assertNull($this->ours()->legacy_id);
    }

    /** Fails if the model starts issuing numbers itself (a lower bound, an observer), whatever its value. */
    public function test_a_bare_order_gets_no_number_beside_migrated_ones(): void
    {
        $this->migrated(2047, 5);
        $this->migrated(1500, 6);

        $first = $this->bare();
        $second = $this->bare();

        $this->assertSame([null, null], [$first->number, $second->number]);
        $this->assertSame([1500, 2047], Order::query()->whereNotNull('number')->orderBy('number')->pluck('number')->all());
    }

    public function test_the_issuing_of_numbers_is_gone_from_the_model(): void
    {
        $model = new ReflectionClass(Order::class);

        $this->assertFalse($model->hasConstant('FIRST_OWN_NUMBER'));
        $this->assertFalse($model->hasMethod('nextNumber'));
    }

    public function test_the_unique_index_stays_and_two_orders_without_a_number_both_save(): void
    {
        $a = $this->bare();
        $b = $this->bare();
        $this->assertNotSame($a->id, $b->id);
        $this->assertSame(2, Order::query()->whereNull('number')->count());

        // P-500: the ids are taken from above every row there is. They used to be the figures 50 and 51, and
        // RefreshDatabase rolls the rows back but not AUTO_INCREMENT, so whether the two orders above had
        // already been given 50 or 51 depended on how many orders earlier tests in this worker had made.
        // Nothing here is about the id; the second one must be refused for its NUMBER, and the message says so.
        $next = (int) DB::table('orders')->max('id') + 1;
        $this->migrated(2047, $next);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('orders_number_unique');
        $this->migrated(2047, $next + 1);
    }

    /**
     * P-240 replaces the old explanation test: the paragraph about the missing number is gone from the
     * card (it stood on all 13 of our orders); the title just says "Замовлення". The title with a number
     * is in OrderHeadingTest.
     */
    public function test_an_order_without_a_number_has_a_plain_title_and_no_explanation(): void
    {
        $order = $this->bare();
        $this->actingAs($this->manager);

        foreach ([OrderResource::getUrl('index').'?order='.$order->id, OrderResource::getUrl('view', ['record' => $order])] as $url) {
            $page = $this->get($url)->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/data-order-heading-number>\s*Замовлення\s*</u', $page, $url);
            $this->assertStringNotContainsString(e(OrderCardPresenter::NUMBER_NONE_REASON), $page, $url);
            $this->assertStringNotContainsString('стара система', $page, $url);
            $this->assertStringNotContainsString('<dt>Номер</dt>', $page, $url);
            $this->assertStringNotContainsString('#100', $page, 'no number-looking figure for an order without one');
        }
    }

    public function test_an_order_without_a_number_is_in_the_list_and_everything_else_works(): void
    {
        // P-500: the order with a chosen id goes first. Made after `ours()` and `bare()` it collides with
        // whichever of them AUTO_INCREMENT happened to hand 3 - and the counter survives RefreshDatabase.
        $this->migrated(2047, 3);
        $order = $this->ours();
        $bare = $this->bare();
        $this->actingAs($this->manager);

        $list = $this->get(OrderResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringContainsString(OrderCardPresenter::NUMBER_NONE, $list);
        $this->assertStringContainsString('#1002047', $list);

        Livewire::test(ListOrders::class)->assertCanSeeTableRecords(Order::query()->get());
        $this->assertNull($bare->number);

        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertSame('900.0000', $order->total_amount, 'price: two days of the step table');
        $this->assertSame(1, $order->items()->count());
        $this->assertSame(BookingStatus::Request->value, DB::table('rental_bookings')->where('order_id', $order->id)->value('status'));

        (new TransitionOrder)($order, OrderStatus::Verbal, $this->manager, 'по телефону');
        (new TransitionOrder)($order->fresh(), OrderStatus::Paid, $this->manager);

        $order = $order->fresh();
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertSame(OrderNumber::PROVISIONAL_FROM, $order->number, 'the transitions do not touch the number');
        $this->assertSame([OrderEventType::Create, OrderEventType::Transition, OrderEventType::Transition], $order->events()->orderBy('id')->get()->pluck('type')->all());
        $this->assertSame(1, DB::table('rental_bookings')->where('order_id', $order->id)->count(), 'the booking stays with the order');
    }

    public function test_search_still_finds_migrated_orders_by_all_three_writings(): void
    {
        // P-500: both chosen ids go in before anything is numbered by the counter (see the test above).
        $target = $this->migrated(2047, 3);
        $decoy = $this->migrated(3, 2047);
        $this->ours();
        $this->actingAs($this->manager);

        foreach (['2047', '#1002047', '1002047'] as $term) {
            Livewire::test(ListOrders::class)
                ->searchTable($term)
                ->assertCanSeeTableRecords([$target])
                ->assertCanNotSeeTableRecords([$decoy]);
        }
    }
}
