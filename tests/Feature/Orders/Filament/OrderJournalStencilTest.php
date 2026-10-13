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
 * docs/tasks/P-271-the-journal-rows-run-together.md: every second row of the journal has a quiet background, the
 * first has none. Nothing here measures how quiet: that is the owner's eye. What is proved is the reach of the
 * rule (the journal's body rows and nothing else), the parity (`even`), and that the dark variant has its own value.
 */
class OrderJournalStencilTest extends TestCase
{
    use RefreshDatabase;

    private const CSS = 'css/filament/orders/order-card.css';

    private const EVENTS = 12;

    private function card(): string
    {
        $client = Client::create(['name' => 'Трафарет Клієнт', 'phone' => '+38 (050) 100-20-33', 'phone_key' => '501002033', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Request, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '803', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
        OrderItem::create(['order_id' => $order->id, 'kind' => OrderItemKind::Sale, 'name_snapshot' => 'Шапка Kama', 'unit_price' => 803, 'quantity' => 1, 'total_price' => 803]);
        for ($i = 1; $i <= self::EVENTS; $i++) {
            OrderEvent::create([
                'order_id' => $order->id, 'type' => OrderEventType::Comment,
                'occurred_at' => sprintf('2026-10-01 10:%02d:00', $i), 'note' => "Запис номер {$i}",
            ]);
        }
        $this->actingAs(User::factory()->fullAccess()->create());

        return $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    /** @return array<string, string> selector => body, for every rule of the file that sets a background on table rows */
    private function rowBackgroundRules(): array
    {
        $css = file_get_contents(resource_path(self::CSS));
        preg_match_all('/([^{}]+)\{([^}]*)\}/', preg_replace('!/\*.*?\*/!s', '', $css), $m, PREG_SET_ORDER);
        $rules = [];
        foreach ($m as $rule) {
            $selector = trim($rule[1]);
            if (str_contains($selector, 'fi-orders-table') && str_contains($selector, 'tr') && str_contains($rule[2], 'background')) {
                $rules[preg_replace('/\s+/', ' ', $selector)] = $rule[2];
            }
        }

        return $rules;
    }

    public function test_a_long_journal_renders_its_rows_inside_the_wrapper_and_the_other_tables_outside(): void
    {
        $html = $this->card();

        preg_match('/<div class="adm-ord-journal">(.*?)<\/div>/su', $html, $wrapped);
        preg_match('/<tbody>(.*?)<\/tbody>/su', $wrapped[1], $body);
        $this->assertSame(self::EVENTS, substr_count($body[1], '<tr'), 'twelve rows, more than ten');

        // What the rule can reach is what stands under the wrapper; the rest of the card has no row of the journal.
        $outside = str_replace($wrapped[0], '', $html);
        $this->assertStringNotContainsString('adm-ord-journal"', $outside);
        $this->assertStringContainsString('Шапка Kama', $outside, 'the items table is on the card, outside');
        $this->assertStringNotContainsString('Запис номер', $outside);
        $this->assertGreaterThanOrEqual(1, substr_count($outside, '<table class="fi-orders-table">'));
    }

    public function test_every_background_rule_on_rows_hangs_on_the_journal_wrapper_alone(): void
    {
        $rules = $this->rowBackgroundRules();

        $this->assertCount(2, $rules, 'light and dark, nothing else sets a row background');
        foreach (array_keys($rules) as $selector) {
            $this->assertMatchesRegularExpression('/^(\.dark )?\.adm-ord-journal \.fi-orders-table tbody tr:nth-child\(even\)$/', $selector);
        }
        $this->assertStringNotContainsString('adm-ord-journal-note', implode(' ', array_keys($rules)), 'the note form shares the prefix, not the rule');
    }

    public function test_the_stencil_is_the_even_rows_so_the_first_one_has_none(): void
    {
        $selectors = implode("\n", array_keys($this->rowBackgroundRules()));

        $this->assertStringContainsString('tr:nth-child(even)', $selectors);
        $this->assertStringNotContainsString('odd', $selectors);
        $this->assertStringNotContainsString('nth-child(2n+1)', $selectors);
        $this->assertStringNotContainsString('thead', $selectors, 'the header row is not striped');
    }

    public function test_the_dark_rule_has_a_value_of_its_own_built_from_a_token_the_file_already_uses(): void
    {
        $rules = $this->rowBackgroundRules();
        $light = $rules['.adm-ord-journal .fi-orders-table tbody tr:nth-child(even)'];
        $dark = $rules['.dark .adm-ord-journal .fi-orders-table tbody tr:nth-child(even)'];

        $this->assertNotSame(trim($light), trim($dark), 'dark is not inherited from light');
        $this->assertMatchesRegularExpression('/color-mix\(in srgb, var\(--gray-500\) \d+%, transparent\)/', $light);
        $this->assertMatchesRegularExpression('/color-mix\(in srgb, var\(--gray-500\) \d+%, transparent\)/', $dark);
        // Quiet, in numbers: a share of grey-500 up to a tenth, never a solid colour.
        foreach ([$light, $dark] as $body) {
            preg_match('/(\d+)%/', $body, $share);
            $this->assertLessThanOrEqual(10, (int) $share[1]);
        }
    }
}
