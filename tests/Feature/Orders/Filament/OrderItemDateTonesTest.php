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
use Filament\Support\Facades\FilamentColor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * docs/tasks/P-267-different-dates-in-an-order-do-not-catch-the-eye.md: the dates cell of a rental line carries a
 * tone: one tone per term from a closed set when the terms differ; none when they agree (owner, 2026-10-13: only
 * what differs is lit) and none for a lone line. Everything goes over real HTTP. Not provable here: that the tones are told apart by an eye
 * and quiet enough; that is the owner's.
 */
class OrderItemDateTonesTest extends TestCase
{
    use RefreshDatabase;

    private const CSS = 'css/filament/orders/order-card.css';

    private function order(): Order
    {
        static $n = 0;
        $n++;
        $client = Client::create(['name' => "Тон Клієнт {$n}", 'phone' => sprintf('+38050%07d', $n), 'phone_key' => sprintf('50%07d', $n), 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '1750', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function rental(Order $order, ?string $from): OrderItem
    {
        $location = Location::firstOrCreate(['code' => 'tone-loc'], ['name' => 'Тест', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $booking = $from === null ? null : RentalBooking::create([
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id, 'order_id' => $order->id, 'catalogue_product_id' => null,
            'quantity' => 1, 'date_from' => $from, 'date_to' => $from === null ? null : date('Y-m-d', strtotime($from.' +3 days')), 'billed_days' => 2, 'is_weekend' => true,
            'unit_price' => 875, 'total_price' => 1750, 'deposit_amount' => '3800', 'status' => BookingStatus::Returned, 'channel' => 'site',
        ]);

        return OrderItem::create([
            'order_id' => $order->id, 'rental_booking_id' => $booking?->id, 'kind' => OrderItemKind::Rental,
            'name_snapshot' => 'Намет Denali', 'unit_price' => 875, 'quantity' => 1, 'total_price' => 1750,
        ]);
    }

    private function page(Order $order): string
    {
        $this->actingAs(User::factory()->fullAccess()->create());

        return $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    /** @return list<array{class: string, text: string}> the 6th cell (dates) of every rental row */
    private function dateCells(string $html): array
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $out = [];
        foreach ((new DOMXPath($doc))->query('//div[@data-group="rental"]//tbody/tr/td[7]') as $td) {
            $out[] = ['class' => trim($td->getAttribute('class')), 'text' => trim($td->textContent)];
        }

        return $out;
    }

    private function tone(array $cell): string
    {
        return preg_match('/adm-ord-dates--(\S+)/', $cell['class'], $m) ? $m[1] : '';
    }

    /** Order 1704 of the legacy: five lines, four terms, two of the lines share one. */
    public function test_different_terms_get_different_tones_and_lines_of_one_term_the_same_one(): void
    {
        $order = $this->order();
        foreach (['2020-03-06', '2020-03-10', '2020-03-06', '2020-03-14', '2020-03-18'] as $from) {
            $this->rental($order, $from);
        }
        $cells = $this->dateCells($this->page($order));

        $tones = array_map($this->tone(...), $cells);
        $this->assertSame(['1', '2', '1', '3', '4'], $tones);
        $this->assertCount(4, array_unique($tones));
        $this->assertSame($cells[0]['text'], $cells[2]['text']);
    }

    public function test_the_dates_stay_text_the_tone_adds_no_word(): void
    {
        $order = $this->order();
        $this->rental($order, '2020-03-06');
        $this->rental($order, '2020-03-10');
        $cells = $this->dateCells($this->page($order));

        $this->assertSame('06.03 — 09.03.2020 (2 дні)', $cells[0]['text']);
        $this->assertSame('10.03 — 13.03.2020 (2 дні)', $cells[1]['text']);
        $this->assertSame('adm-ord-dates adm-ord-dates--1', $cells[0]['class']);
    }

    /** Owner, 2026-10-13: only different terms are lit. Equal terms give an empty cell, the same as a lone line. */
    public function test_equal_terms_get_no_colour_at_all(): void
    {
        $order = $this->order();
        foreach (range(1, 3) as $_) {
            $this->rental($order, '2020-03-06');
        }
        $html = $this->page($order);

        $this->assertSame(['', '', ''], array_map(fn ($c) => $c['class'], $this->dateCells($html)));
        $this->assertStringNotContainsString('adm-ord-dates', $html);
        $this->assertSame([null, null, null], P::dateTones($order->items()->with('rentalBooking')->get()));
    }

    public function test_a_lone_line_has_no_tone(): void
    {
        $order = $this->order();
        $this->rental($order, '2020-03-06');

        $this->assertSame([''], array_map(fn ($c) => $c['class'], $this->dateCells($this->page($order))));
    }

    public function test_a_line_without_a_booking_neither_takes_a_tone_nor_makes_another_line_compare(): void
    {
        $order = $this->order();
        $this->rental($order, '2020-03-06');
        $lonely = $this->rental($order, null);
        $this->assertNull($lonely->rental_booking_id);

        $html = $this->page($order);
        $this->assertStringNotContainsString('adm-ord-dates', $html, 'one booking is one line to compare');

        $this->rental($order, '2020-03-06');
        $this->assertStringNotContainsString('adm-ord-dates', $this->page($order), 'two bookings of one term are not lit either');
        $this->rental($order, '2020-03-10');
        $this->assertStringContainsString('adm-ord-dates--1', $this->page($order));
    }

    public function test_more_terms_than_tones_does_not_fail_and_the_rest_share_the_spare_tone(): void
    {
        $order = $this->order();
        foreach (range(1, 7) as $day) {
            $this->rental($order, sprintf('2020-04-%02d', $day));
        }
        $this->rental($order, '2020-04-06');

        $tones = array_map($this->tone(...), $this->dateCells($this->page($order)));

        $this->assertSame(['1', '2', '3', '4', 'more', 'more', 'more', 'more'], $tones);
    }

    public function test_the_deposit_and_events_tables_and_the_sale_group_carry_no_tone(): void
    {
        $order = $this->order();
        $this->rental($order, '2020-03-06');
        $this->rental($order, '2020-03-10');
        OrderItem::create(['order_id' => $order->id, 'kind' => OrderItemKind::Sale, 'name_snapshot' => 'Шапка Kama', 'unit_price' => 803, 'quantity' => 1, 'total_price' => 803]);
        $html = $this->page($order);

        $this->assertSame(2, substr_count($html, 'adm-ord-dates adm-ord-dates--'), 'exactly the two dates cells');
        preg_match('/data-group="sale".*?<\/table>/su', $html, $sale);
        $this->assertStringNotContainsString('adm-ord-dates', $sale[0]);
        $this->assertStringContainsString('<table class="fi-orders-table">', $html, 'the shared table tag is untouched');
    }

    public function test_every_tone_the_presenter_can_give_has_a_light_and_a_dark_rule_that_hangs_on_its_own_class(): void
    {
        $css = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path(self::CSS)));
        preg_match_all('/([^{}]+)\{([^}]*)\}/', $css, $m, PREG_SET_ORDER);
        $rules = [];
        foreach ($m as $rule) {
            if (str_contains($rule[1], 'adm-ord-dates')) {
                $rules[trim($rule[1])] = $rule[2];
            }
        }

        $tones = [...P::DATE_TONES, P::DATE_TONE_MORE];
        $this->assertCount(count($tones) * 2, $rules);
        foreach ($tones as $tone) {
            $this->assertArrayHasKey(".adm-ord-dates--{$tone}", $rules);
            $this->assertArrayHasKey(".dark .adm-ord-dates--{$tone}", $rules);
            $this->assertNotSame($rules[".adm-ord-dates--{$tone}"], $rules[".dark .adm-ord-dates--{$tone}"]);
        }
        foreach ($rules as $body) {
            $this->assertMatchesRegularExpression('/^\s*background: color-mix\(in srgb, var\(--(gray|primary|warning|success|danger|info)-500\) \d+%, transparent\);\s*$/', $body);
        }
        $this->assertCount(count($tones), array_unique(array_map(fn ($t) => $rules[".adm-ord-dates--{$t}"], $tones)), 'the tones are told apart');
    }

    /**
     * The family of each tone, read from the CSS the screen loads: tone => family name.
     *
     * @return array<string, string>
     */
    private function toneFamilies(): array
    {
        $css = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path(self::CSS)));
        preg_match_all('/^\.adm-ord-dates--(\w+)\s*\{[^}]*var\(--(\w+)-500\)/m', $css, $m, PREG_SET_ORDER);

        return array_column($m, 2, 1);
    }

    /**
     * The colour of a tone is told apart by its VALUE, not by the name of its family: Filament's `warning` and the
     * panel's `primary` are both Amber, two names for one colour (P-267 reopened: terms 1 and 4 of order 2044 were painted
     * byte for byte alike while a test on names was green). The values are read from FilamentColor, which holds
     * what the panel really set, so a theme that makes two of the used families equal turns this red too.
     */
    public function test_no_two_tones_are_the_same_colour_by_value(): void
    {
        $this->page($this->order());
        $families = $this->toneFamilies();
        $this->assertSame([...P::DATE_TONES, P::DATE_TONE_MORE], array_map('strval', array_keys($families)), 'every tone is read from the CSS');

        $colors = FilamentColor::getColors();
        $values = [];
        foreach ($families as $tone => $family) {
            $this->assertArrayHasKey($family, $colors, "family {$family} of tone {$tone} is registered");
            $values[$tone] = (string) $colors[$family][500];
        }

        $this->assertCount(count($values), array_unique($values), 'tones by value: '.json_encode($values));
    }
}
