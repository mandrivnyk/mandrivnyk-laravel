<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-265-the-note-column-gets-the-least-room.md: the journal gives the spare width to its
 * "Примітка" column. The three tables share `.fi-orders-table`, so the rule hangs on a wrapper that only the
 * journal has. No browser test exists in the project, so widths are not measured: what is proved is that the
 * rule can reach the journal's table and nothing else, and that the shared rules are as they were.
 */
class OrderJournalWidthTest extends TestCase
{
    use RefreshDatabase;

    private const CSS = 'css/filament/orders/order-card.css';

    private function card(): string
    {
        $client = Client::create(['name' => 'Ширина Клієнт', 'phone' => '+38 (050) 100-20-32', 'phone_key' => '501002032', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '803', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
        OrderItem::create(['order_id' => $order->id, 'kind' => OrderItemKind::Sale, 'name_snapshot' => 'Шапка Kama', 'unit_price' => 803, 'quantity' => 1, 'total_price' => 803]);
        OrderEvent::create([
            'order_id' => $order->id, 'type' => OrderEventType::Comment, 'occurred_at' => '2026-10-01 10:00:00',
            'note' => 'Клієнт просив передзвонити після шостої вечора, бо до того часу буде в дорозі, і окремо попередити про розмір взуття.',
        ]);
        $this->actingAs(User::factory()->fullAccess()->create());

        return $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    public function test_only_the_journal_table_sits_inside_the_wrapper_the_rule_needs(): void
    {
        $html = $this->card();

        $this->assertSame(1, substr_count($html, 'class="adm-ord-journal"'), 'one wrapper on the whole card');
        preg_match('/<div class="adm-ord-journal">(.*?)<\/div>/su', $html, $wrapped);
        $this->assertSame(1, substr_count($wrapped[1], '<table'), 'one table in it');
        $this->assertStringContainsString('<th>Коли</th><th>Що</th><th>Хто</th><th>Примітка</th>', $wrapped[1]);
        $this->assertStringContainsString('передзвонити після шостої', $wrapped[1]);

        // The items table is on the card, shares the class, and is outside the wrapper.
        $this->assertSame(2, substr_count($html, '<table class="fi-orders-table">'));
        $this->assertStringContainsString('Шапка Kama', $html);
        $this->assertStringNotContainsString('Шапка Kama', $wrapped[1]);
    }

    public function test_the_wrapper_exists_in_the_journal_template_alone(): void
    {
        $found = [];
        foreach (glob(resource_path('views/filament/orders/*.blade.php')) as $file) {
            if (str_contains(file_get_contents($file), 'adm-ord-journal')) {
                $found[] = basename($file);
            }
        }
        $this->assertSame(['events.blade.php'], $found, 'items and deposit templates do not carry it');
    }

    public function test_the_rule_gives_the_first_three_columns_their_content_and_one_line(): void
    {
        $css = file_get_contents(resource_path(self::CSS));
        preg_match('/\.adm-ord-journal \.fi-orders-table th:not\(:last-child\),\s*\.adm-ord-journal \.fi-orders-table td:not\(:last-child\)\s*\{([^}]*)\}/', $css, $rule);

        $this->assertNotEmpty($rule, 'the journal rule exists');
        $this->assertMatchesRegularExpression('/width:\s*1%/', $rule[1]);
        $this->assertMatchesRegularExpression('/white-space:\s*nowrap/', $rule[1]);
        $this->assertSame(1, substr_count($css, 'adm-ord-journal'.' .fi-orders-table th'), 'one selector pair, nothing wider');
    }

    public function test_the_shared_table_rules_are_unchanged(): void
    {
        $css = file_get_contents(resource_path(self::CSS));

        $this->assertStringContainsString(".fi-orders-table {\n    width: 100%;\n    border-collapse: collapse;\n    font-size: 0.8125rem;\n    line-height: 1.125rem;\n}", $css);
        $this->assertStringContainsString(".fi-orders-table th,\n.fi-orders-table td {\n    text-align: left;\n    vertical-align: top;\n    padding: 0.375rem 0.5rem;\n    border-bottom: 1px solid var(--gray-100);\n}", $css);
        $this->assertStringContainsString(".fi-orders-table th {\n    font-weight: 600;\n    color: var(--gray-500);\n    white-space: nowrap;\n}", $css);
        $this->assertStringContainsString(".fi-orders-table .fi-orders-num {\n    text-align: right;\n    white-space: nowrap;\n}", $css);
        $this->assertSame(md5_file(resource_path(self::CSS)), md5_file(public_path('css/app/orders-order-card.css')), 'M-19: the published copy is current');
    }
}
