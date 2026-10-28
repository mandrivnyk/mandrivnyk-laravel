<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter as P;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * docs/tasks/P-275-the-positions-block-does-not-add-up.md: the closing row of the rental table and the hover of a row.
 * Everything over real HTTP except the 30 % gap, which the database cannot hold (order_items.total_price is NOT NULL)
 * and which is therefore checked on unsaved models. Not provable here: that the hover is visible to an eye.
 */
class OrderItemTotalsTest extends TestCase
{
    use RefreshDatabase;

    private function order(): Order
    {
        static $n = 0;
        $n++;
        $client = Client::create(['name' => "Разом Клієнт {$n}", 'phone' => sprintf('+38067%07d', $n), 'phone_key' => sprintf('67%07d', $n), 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '1750', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function line(Order $order, int $qty, int $total, int $days, bool $weekend, ?string $deposit): OrderItem
    {
        $location = Location::firstOrCreate(['code' => 'tot-loc'], ['name' => 'Тест', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $booking = RentalBooking::create([
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id, 'order_id' => $order->id, 'catalogue_product_id' => null,
            'quantity' => $qty, 'date_from' => '2020-03-06', 'date_to' => '2020-03-09', 'billed_days' => $days, 'is_weekend' => $weekend,
            'unit_price' => $total / $qty, 'total_price' => $total, 'deposit_amount' => $deposit, 'status' => BookingStatus::Returned, 'channel' => 'site',
        ]);

        return OrderItem::create([
            'order_id' => $order->id, 'rental_booking_id' => $booking->id, 'kind' => OrderItemKind::Rental,
            'name_snapshot' => 'Намет Denali', 'unit_price' => $total / $qty, 'quantity' => $qty, 'total_price' => $total,
        ]);
    }

    private function xpath(Order $order): DOMXPath
    {
        $this->actingAs(User::factory()->fullAccess()->create());
        $html = $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    /** @return array<string, string> the cells of the closing row by name */
    private function totals(Order $order): array
    {
        $out = [];
        foreach ($this->xpath($order)->query('//div[@data-group="rental"]//tfoot[@data-items-total]//td[@data-total]') as $td) {
            $out[$td->getAttribute('data-total')] = trim(preg_replace('/\s+/u', ' ', $td->textContent));
        }

        return $out;
    }

    public function test_the_four_columns_are_added_up_and_the_price_is_left_empty(): void
    {
        $order = $this->order();
        $this->line($order, 1, 330, 2, true, '3300');
        $this->line($order, 2, 1200, 2, true, '4500');
        $t = $this->totals($order);

        $this->assertSame('3', $t['quantity']);
        $this->assertSame('1 530 грн', $t['sum']);
        $this->assertSame('459 грн', $t['prepay']);
        $this->assertSame('7 800 грн', $t['deposit']);
        $this->assertSame('', $t['price']);
    }

    public function test_days_and_weekend_repeat_when_all_lines_agree_and_are_never_added(): void
    {
        $order = $this->order();
        $this->line($order, 1, 330, 6, true, '3300');
        $this->line($order, 1, 330, 6, true, '3300');
        $t = $this->totals($order);

        $this->assertSame('6 днів', $t['days'], '6 and 6 days is 6, not 12, and the word comes with it (the owner, 2026-10-14)');
        $this->assertSame('так', $t['weekend']);
    }

    public function test_days_and_weekend_say_different_when_the_lines_disagree(): void
    {
        $order = $this->order();
        $this->line($order, 1, 330, 2, true, '3300');
        $this->line($order, 1, 330, 3, false, '3300');
        $t = $this->totals($order);

        $this->assertSame('різні', $t['days']);
        $this->assertSame('різні', $t['weekend']);
    }

    public function test_the_deposit_cell_in_the_three_states(): void
    {
        $none = $this->order();
        $this->line($none, 1, 330, 2, true, null);
        $this->line($none, 1, 330, 2, true, null);
        $this->assertSame('невідомо', $this->totals($none)['deposit'], 'all unknown: the word, never 0');

        $partial = $this->order();
        $this->line($partial, 1, 330, 2, true, '3300');
        $this->line($partial, 1, 330, 2, true, null);
        $this->assertSame('3 300 грн (1 без застави)', $this->totals($partial)['deposit']);

        $all = $this->order();
        $this->line($all, 1, 330, 2, true, '3300');
        $this->line($all, 1, 330, 2, true, '0');
        $this->assertSame('3 300 грн', $this->totals($all)['deposit'], 'a known nought is a known deposit');
    }

    public function test_a_line_without_a_prepayment_figure_is_counted_not_added_as_nought(): void
    {
        $lines = function (?string ...$totals): Collection {
            return collect($totals)->map(fn ($t) => (new OrderItem(['quantity' => 1, 'total_price' => $t]))->setRelation('rentalBooking', null));
        };

        $partial = P::itemTotals($lines('1000', null, '500'));
        $this->assertSame(['450 грн', 'partial', 1], [$partial['prepay'], $partial['prepay_state'], $partial['prepay_missing']]);

        $none = P::itemTotals($lines(null, null));
        $this->assertSame(['none', 2], [$none['prepay_state'], $none['prepay_missing']]);

        $all = P::itemTotals($lines('1000', '500'));
        $this->assertSame(['450 грн', 'all', 0], [$all['prepay'], $all['prepay_state'], $all['prepay_missing']]);
    }

    public function test_the_closing_row_is_a_tfoot_and_the_rows_alone_are_the_body_the_hover_lights(): void
    {
        $order = $this->order();
        $this->line($order, 1, 330, 2, true, '3300');
        $this->line($order, 1, 330, 2, true, '3300');
        OrderItem::create(['order_id' => $order->id, 'kind' => OrderItemKind::Sale, 'name_snapshot' => 'Шапка Kama', 'unit_price' => 803, 'quantity' => 1, 'total_price' => 803]);
        $x = $this->xpath($order);

        $this->assertSame(1, $x->query('//div[@data-group="rental"]/table/tfoot/tr[@class="adm-ord-items-total"]')->length);
        // P-288: the hover is the class `adm-rows` on the group that wraps the table (P-284), which names the rows of the BODY only; both groups
        // carry it, the closing row is outside the body. (Before: `adm-ord-item-row` on the rental rows alone.)
        $this->assertSame(2, $x->query('//div[@data-group="rental"][contains(@class,"adm-rows")]/table/tbody/tr')->length);
        $this->assertSame(0, $x->query('//div[@data-group="rental"]/table/tbody/tr[td[contains(@class,"adm-ord-items-total")] or @class="adm-ord-items-total"]')->length, 'no total among the rows');
        $this->assertSame(0, $x->query('//tfoot//tr[contains(@class,"adm-rows")]')->length);
        $this->assertSame(1, $x->query('//div[@data-group="sale"][contains(@class,"adm-rows")]/table/tbody/tr')->length, 'the sale group is lit too');
        $this->assertSame(0, $x->query('//div[@data-group="sale"]//tfoot')->length);
    }

    /** P-282: the closing row has as many cells as the head, so the merged term column keeps the days under it. */
    public function test_the_closing_row_has_as_many_cells_as_the_head(): void
    {
        $order = $this->order();
        $this->line($order, 1, 330, 2, true, '3300');
        $this->line($order, 1, 330, 2, true, '3300');
        $x = $this->xpath($order);

        $this->assertSame(
            $x->query('//div[@data-group="rental"]//thead/tr/th')->length,
            $x->query('//div[@data-group="rental"]//tfoot/tr/td')->length,
        );
    }

    public function test_a_lone_line_has_no_closing_row(): void
    {
        $order = $this->order();
        $this->line($order, 1, 330, 2, true, '3300');

        $this->assertSame([], $this->totals($order));
    }

    public function test_the_hover_rule_of_the_lines_is_the_shared_one_with_the_one_variable(): void
    {
        $css = file_get_contents(resource_path('css/filament/admin-base.css'));
        $this->assertStringContainsString('.adm-rows.adm-rows.adm-rows tbody tr:hover { background-color: var(--adm-row-hover); }', $css);

        $card = file_get_contents(resource_path('css/filament/orders/order-card.css'));
        $this->assertStringNotContainsString('.adm-ord-item-row:hover', $card);
    }
}
