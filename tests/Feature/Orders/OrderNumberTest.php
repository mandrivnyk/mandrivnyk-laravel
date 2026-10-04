<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ListOrders;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-93-shop-settings.md, P-98: the client read `#1002050` in his letter;
 * the number is stored in `orders.number` (not `id`, not `legacy_id`), shown by
 * the format, and found by any written form.
 *
 * Every order here is made with an `id` that differs from its `number`: in an
 * empty database the two coincide by construction and a test proves nothing
 * (P-93 passed that way while 0 of 1 707 real rows matched).
 */
class OrderNumberTest extends TestCase
{
    use RefreshDatabase;

    /** The id is forced away from the number: they never coincide in these tests. */
    private function order(?int $number, string $phone = '+38 (050) 100-20-30', ?int $id = null): Order
    {
        static $n = 0;
        $n++;
        $client = Client::create([
            'name' => "Номер Клієнт {$n}", 'phone' => $phone,
            'phone_key' => substr(preg_replace('/\D+/', '', $phone), -9), 'source_site' => 'prokat',
        ]);

        $order = new Order([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Returned, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => 1750, 'discount_amount' => 0, 'shipping_amount' => 0,
            'legacy_id' => $number, 'number' => $number,
        ]);
        if ($id !== null) {
            $order->id = $id;
        }
        $order->save();

        return $order;
    }

    public function test_the_number_is_shown_by_the_format_and_stays_a_number_in_the_database(): void
    {
        $order = $this->order(2050, id: 3);
        $this->assertNotSame($order->number, $order->id);

        $this->assertSame('#1002050', OrderNumber::format(2050));
        $this->assertNull(OrderNumber::format(null));

        $this->assertSame('2050', (string) DB::table('orders')->where('id', $order->id)->value('number'));
        $this->assertSame('bigint', Schema::getColumnType('orders', 'number'));
        $this->assertSame(2050, Order::find($order->id)->number);

        $this->actingAs(User::factory()->fullAccess()->create());
        $list = $this->get(OrderResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringContainsString('#1002050', $list);
        $this->assertStringNotContainsString('#1003', $list, 'the id (3) is not the number');
        $card = $this->get(OrderResource::getUrl('index').'?order='.$order->id)->getContent();
        $this->assertMatchesRegularExpression('/<dt>Номер<\/dt>\s*<dd>#1002050<\/dd>/u', $card);
        $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertSee('#1002050');
    }

    public function test_the_format_is_the_setting_not_a_constant(): void
    {
        RentalShopSetting::current()->update(['order_number_format' => 'M-{$order.id}-X']);

        $this->assertSame('M-2050-X', OrderNumber::format(2050));
        $this->assertSame([2050], OrderNumber::candidates('M-2050-X'));
        $this->assertSame([2050], OrderNumber::candidates('2050'));
        $this->assertSame([], OrderNumber::candidates('#1002050x'));
    }

    public function test_search_finds_the_order_by_2047_by_hash_1002047_and_by_1002047_on_ids_that_differ(): void
    {
        // The target has id 3 and number 2047; the decoy has id 2047 and number 3.
        // A search that looked at `id` (as P-93 effectively did) would find the decoy.
        $target = $this->order(2047, '+38 (067) 777-11-22', id: 3);
        $decoy = $this->order(3, '+38 (093) 888-33-44', id: 2047);
        $this->assertSame([3, 2047], [$target->id, $target->number]);
        $this->assertSame([2047, 3], [$decoy->id, $decoy->number]);
        $this->actingAs(User::factory()->fullAccess()->create());

        foreach (['2047', '#1002047', '1002047', ' #1002047 '] as $term) {
            Livewire::test(ListOrders::class)
                ->searchTable($term)
                ->assertCanSeeTableRecords([$target])
                ->assertCanNotSeeTableRecords([$decoy]);
        }
    }

    public function test_the_number_search_adds_to_the_phone_and_name_search_and_removes_nothing(): void
    {
        $byNumber = $this->order(2050, '+38 (067) 111-22-33', id: 11);
        $byPhone = $this->order(7777, '+38 (050) 205-00-99', id: 12);
        $neither = $this->order(8888, '+38 (093) 999-00-11', id: 13);
        $this->actingAs(User::factory()->fullAccess()->create());

        Livewire::test(ListOrders::class)
            ->searchTable('2050')
            ->assertCanSeeTableRecords([$byNumber, $byPhone])
            ->assertCanNotSeeTableRecords([$neither]);

        Livewire::test(ListOrders::class)
            ->searchTable('+38 (093) 999-00-11')
            ->assertCanSeeTableRecords([$neither])
            ->assertCanNotSeeTableRecords([$byNumber, $byPhone]);
    }

    public function test_sorting_by_number_is_numeric_not_textual(): void
    {
        foreach ([20000, 999, 1000, 1002050, 5] as $number) {
            $this->order($number);
        }

        $this->assertSame([5, 999, 1000, 20000, 1002050], Order::query()->orderBy('number')->pluck('number')->all());
        $this->assertSame([1002050, 20000, 1000, 999, 5], Order::query()->orderByDesc('number')->pluck('number')->all());
    }

    public function test_the_first_own_order_gets_2048_and_the_numbers_never_repeat(): void
    {
        // Legacy-like rows: ids far from numbers, the largest number 2047.
        $this->order(2047, id: 5);
        $this->order(1500, id: 6);

        $client = Client::create(['name' => 'Наш Клієнт', 'phone' => '+38 (050) 000-00-01', 'phone_key' => '500000001', 'source_site' => 'prokat']);
        $make = fn (): Order => Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => 0, 'discount_amount' => 0, 'shipping_amount' => 0,
        ]);

        $first = $make();
        $second = $make();
        $third = $make();

        $this->assertSame(2048, $first->number);
        $this->assertSame([2048, 2049, 2050], [$first->number, $second->number, $third->number]);
        $this->assertNotSame($first->id, $first->number, 'id and number are different things');
        $this->assertNull($first->legacy_id);
        $this->assertSame(Order::count(), DB::table('orders')->distinct()->count('number'));
    }

    public function test_the_number_column_is_unique(): void
    {
        $this->order(2047, id: 5);

        $this->expectException(QueryException::class);
        $this->order(2047, id: 6);
    }

    public function test_the_empty_database_starts_at_2048_not_at_one(): void
    {
        $this->assertSame(2048, Order::nextNumber());
    }
}
