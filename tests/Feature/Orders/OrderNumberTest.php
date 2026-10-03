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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * docs/tasks/P-93-shop-settings.md: the client read `#1002050` in his letter;
 * the number is stored as 2050 and shown by the format, and found by any form.
 */
class OrderNumberTest extends TestCase
{
    use RefreshDatabase;

    private function order(?int $number, string $phone = '+38 (050) 100-20-30'): Order
    {
        static $n = 0;
        $n++;
        $client = Client::create([
            'name' => "Номер Клієнт {$n}", 'phone' => $phone,
            'phone_key' => substr(preg_replace('/\D+/', '', $phone), -9), 'source_site' => 'prokat',
        ]);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Returned, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => 1750, 'discount_amount' => 0, 'shipping_amount' => 0, 'legacy_id' => $number,
        ]);
    }

    public function test_the_number_is_shown_by_the_format_and_stays_a_number_in_the_database(): void
    {
        $order = $this->order(2050);

        $this->assertSame('#1002050', OrderNumber::format(2050));
        $this->assertNull(OrderNumber::format(null));

        $this->assertSame('2050', (string) DB::table('orders')->where('id', $order->id)->value('legacy_id'));
        $this->assertSame('bigint', Schema::getColumnType('orders', 'legacy_id'));
        $this->assertSame(2050, Order::find($order->id)->legacy_id);

        $this->actingAs(User::factory()->fullAccess()->create());
        $list = $this->get(OrderResource::getUrl('index'))->assertOk()->getContent();
        $this->assertStringContainsString('#1002050', $list);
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

    public function test_the_order_without_a_number_shows_a_dash_as_before(): void
    {
        $order = $this->order(null);
        $this->actingAs(User::factory()->fullAccess()->create());

        $card = $this->get(OrderResource::getUrl('index').'?order='.$order->id)->getContent();
        $this->assertMatchesRegularExpression('/<dt>Номер<\/dt>\s*<dd>—<\/dd>/u', $card);
    }

    public function test_search_finds_the_order_by_2050_by_hash_1002050_and_by_1002050(): void
    {
        $target = $this->order(2050, '+38 (067) 777-11-22');
        $other = $this->order(2051, '+38 (093) 888-33-44');
        $this->actingAs(User::factory()->fullAccess()->create());

        foreach (['2050', '#1002050', '1002050', ' #1002050 '] as $term) {
            Livewire::test(ListOrders::class)
                ->searchTable($term)
                ->assertCanSeeTableRecords([$target])
                ->assertCanNotSeeTableRecords([$other]);
        }
    }

    public function test_the_number_search_adds_to_the_phone_and_name_search_and_removes_nothing(): void
    {
        $byNumber = $this->order(2050, '+38 (067) 111-22-33');
        $byPhone = $this->order(7777, '+38 (050) 205-00-99');
        $neither = $this->order(8888, '+38 (093) 999-00-11');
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

        $this->assertSame([5, 999, 1000, 20000, 1002050], Order::query()->orderBy('legacy_id')->pluck('legacy_id')->all());
        $this->assertSame([1002050, 20000, 1000, 999, 5], Order::query()->orderByDesc('legacy_id')->pluck('legacy_id')->all());
    }
}
