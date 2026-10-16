<?php

namespace Tests\Feature\Orders\Filament;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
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
use Tests\TestCase;

/**
 * docs/tasks/P-282 (reopened 2026-10-14): the widths of the items table. The sizes themselves are a browser's, not
 * PHP's: they were measured in Chromium and are written in the card. What a test can hold is the two things the
 * sizes hang on: the markup says which cell is the name and which parts of the term are unbreakable (and puts no
 * no-break space in the text), and the stylesheet says that the name alone takes the room. Over real HTTP.
 */
class OrderItemWidthsTest extends TestCase
{
    use RefreshDatabase;

    private const CSS = 'css/filament/orders/order-card.css';

    private function html(): string
    {
        $client = Client::create(['name' => 'Ширина Клієнт', 'phone' => '+380501234567', 'phone_key' => '501234567', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '3500', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
        $location = Location::firstOrCreate(['code' => 'width-loc'], ['name' => 'Тест', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        foreach (['2020-03-06', '2020-03-10'] as $from) {
            $booking = RentalBooking::create([
                'pickup_location_id' => $location->id, 'return_location_id' => $location->id, 'order_id' => $order->id, 'catalogue_product_id' => null,
                'quantity' => 1, 'date_from' => $from, 'date_to' => date('Y-m-d', strtotime($from.' +3 days')), 'billed_days' => 2, 'is_weekend' => true,
                'unit_price' => 875, 'total_price' => 1750, 'deposit_amount' => '3800', 'status' => BookingStatus::Returned, 'channel' => 'site',
            ]);
            OrderItem::create([
                'order_id' => $order->id, 'rental_booking_id' => $booking->id, 'kind' => OrderItemKind::Rental,
                'name_snapshot' => 'Намет Denali', 'unit_price' => 875, 'quantity' => 1, 'total_price' => 1750,
            ]);
        }
        OrderItem::create(['order_id' => $order->id, 'kind' => OrderItemKind::Sale, 'name_snapshot' => 'Шапка Kama', 'unit_price' => 803, 'quantity' => 1, 'total_price' => 803]);
        $this->actingAs(User::factory()->fullAccess()->create());

        return $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    public function test_every_cell_of_the_name_column_says_so_in_each_group_including_the_closing_row(): void
    {
        $x = $this->xpath($this->html());

        foreach (['rental', 'sale'] as $group) {
            $cells = $x->query("//div[@data-group=\"{$group}\"]//tr/*[contains(concat(' ', normalize-space(@class), ' '), ' adm-ord-name ')]");
            $expected = $x->query("//div[@data-group=\"{$group}\"]//tr")->length;
            $this->assertSame($expected, $cells->length, "{$group}: the head, every row and the closing row: the column is the name in every cell");
        }
        $this->assertSame(1, $x->query('//div[@data-group="rental"]//tfoot//td[@class="adm-ord-name"]')->length, 'the closing row too: one cell of the column that is not marked makes the column not the one that takes the room');
        $this->assertSame(0, $x->query('//div[@data-group="rental"]//th[@class="adm-ord-name"][normalize-space() != "Назва"]')->length);
        $this->assertSame('Назва', trim($x->query('//div[@data-group="rental"]//th[@class="adm-ord-name"]')->item(0)->textContent));
    }

    public function test_the_term_is_two_unbreakable_parts_with_one_plain_space_between_them_and_no_no_break_space(): void
    {
        $x = $this->xpath($this->html());

        $cells = $x->query('//div[@data-group="rental"]//tbody/tr/td[7]');
        $this->assertSame(2, $cells->length);
        foreach ($cells as $td) {
            $this->assertSame(1, $x->query('./span[@class="adm-ord-term-dates"]', $td)->length);
            $this->assertSame(1, $x->query('./span[contains(@class,"adm-ord-term-days")]', $td)->length);
            $this->assertContains(trim($td->textContent), ['06.03 — 09.03.2020 (2 дні)', '10.03 — 13.03.2020 (2 дні)']);
            $this->assertStringNotContainsString("\u{00A0}", $td->textContent);
            $this->assertStringNotContainsString("\u{202F}", $td->textContent);
            $this->assertStringNotContainsString('&nbsp;', $td->ownerDocument->saveHTML($td));
        }
        $this->assertSame(' ', $cells->item(0)->childNodes->item(1)->textContent, 'between the two spans stands one plain space: the only place to break');
    }

    /** @return array<string, string> selector => body, comments cut */
    private function rules(): array
    {
        $css = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path(self::CSS)));
        preg_match_all('/([^{}@]+)\{([^{}]*)\}/', $css, $m, PREG_SET_ORDER);
        $rules = [];
        foreach ($m as $r) {
            $rules[preg_replace('/\s+/', ' ', trim($r[1]))] ??= trim(preg_replace('/\s+/', ' ', $r[2]));
        }

        return $rules;
    }

    public function test_the_stylesheet_gives_the_room_to_the_name_and_shrinks_every_other_cell_to_its_content(): void
    {
        $rules = $this->rules();

        $this->assertSame('width: 1px; white-space: nowrap;', $rules['.fi-orders-group .fi-orders-table th, .fi-orders-group .fi-orders-table td'], 'every cell, whatever its place in the row: the order is the reader\'s (P-283)');
        $this->assertSame('width: auto; max-width: 24rem; white-space: normal;', $rules['.fi-orders-group .fi-orders-table .adm-ord-name'], 'the name wraps after its ceiling (24rem = 384 px) instead of pulling the table');
        $this->assertSame('width: auto; max-width: 100%;', $rules['.fi-orders-group .fi-orders-table'], 'P-282 (left edge): the table is as wide as its content, at the left edge, and no wider than the block; the free room belongs to no column');
        $this->assertSame('white-space: nowrap;', $rules['.adm-ord-term-dates, .adm-ord-term-days']);
        $this->assertSame('width: 3.5rem;', $rules['.fi-orders-group .fi-orders-table .fi-orders-thumb, .fi-orders-group .fi-orders-table .fi-orders-thumb-head']);
    }

    public function test_no_rule_of_the_block_is_bound_to_a_place_in_the_row_or_to_a_width_in_pixels_of_a_column(): void
    {
        $css = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path(self::CSS)));
        preg_match('/\.fi-orders-group \.fi-orders-table th,.*?(?=\.adm-ord-journal|\z)/s', $css, $block);

        $this->assertStringNotContainsString('nth-child', $block[0]);
        $this->assertStringNotContainsString('nth-of-type', $block[0]);
        $this->assertDoesNotMatchRegularExpression('/min-width|max-width:\s*\d+px\s*;|width:\s*\d{2,}px/', preg_replace('/@container \(max-width: \d+px\)/', '', $block[0]), 'no column has a width of its own, but the 1px that means "as the content"');
        $this->assertStringNotContainsString('font-size', $block[0], 'the type is not made smaller');
    }

    public function test_the_term_wraps_only_in_a_narrow_block_and_only_between_its_two_parts(): void
    {
        $css = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path(self::CSS)));

        $this->assertMatchesRegularExpression('/\.fi-orders-group\s*\{\s*container-type:\s*inline-size;\s*\}/', $css);
        $this->assertMatchesRegularExpression('/@container \(max-width: 840px\)\s*\{\s*\.fi-orders-group \.fi-orders-table td:has\(> \.adm-ord-term-dates\)\s*\{\s*white-space: normal;\s*\}\s*\}/', $css);
        $this->assertMatchesRegularExpression('/@container \(max-width: 780px\)\s*\{[^@]*padding-left: 0\.25rem;\s*padding-right: 0\.25rem;/', $css);
        $this->assertDoesNotMatchRegularExpression('/white-space:\s*normal[^}]*\}[^@]*adm-ord-term-(dates|days)\s*\{[^}]*normal/', $css);
    }

    public function test_the_other_tables_of_the_card_carry_no_mark_of_the_items(): void
    {
        $x = $this->xpath($this->html());

        $this->assertSame(0, $x->query('//div[contains(concat(" ", normalize-space(@class), " "), " fi-orders-group ") and not(@data-group)]')->length);
        $this->assertSame(0, $x->query('//table[not(ancestor::div[@data-group])]//*[contains(@class,"adm-ord-name")]')->length, 'the deposit and the events tables carry no mark of the items');
    }
}
