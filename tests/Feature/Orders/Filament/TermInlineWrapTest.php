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
use App\Modules\Rental\Models\RentalShopSetting;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * docs/tasks/P-291: "in the same line" means "in one line while the table fits". Below the container step of P-282 (840 px)
 * the term cell may wrap between its two parts in BOTH places of the length, and no rule of the narrow block takes that
 * back for "inline" (it did: `white-space: nowrap` on `td.adm-ord-term--inline`, at any width, and the table left its block).
 *
 * The widths themselves are a browser's, measured in Chromium on the rendered page (2026-10-16, dev data, setting held in
 * memory, window 805 px = block 694 px, the card at its full width). Table width minus block width, px; before the change
 * (inline) / after it (inline) / "under", which was and is the reference:
 *   order legacy 1648, month_word_head: 27 / 0 / 0;  full: 56 / 14 / 14
 *   order 1457 (12 lines), month_word_head: 3 / 0 / 0;  full: 89 / 40 / 40
 *   order 546 (13 lines), month_word_head: 44 / 11 / 11;  full: 116 / 75 / 75
 * What a test here can hold is the rule that produces those numbers: the cascade of the stylesheet for the term cell at a
 * given block width, evaluated below, over the real page (the class of the cell comes from the setting, the parts of the
 * term from the format). The wide screen is untouched: above 840 px only the base rule of the group (`nowrap`) speaks of the cell, as before.
 */
class TermInlineWrapTest extends TestCase
{
    use RefreshDatabase;

    private const CSS = 'css/filament/orders/order-card.css';

    /** @return array<string, array{string, int, string, string}> state, container width, format, white-space the term cell gets (wide: the base rule of the group, nowrap, as before) */
    public static function table(): array
    {
        $rows = [];
        foreach (['under', 'inline'] as $place) {
            foreach ([1200, 841, 840, 805, 780, 740] as $width) {
                foreach (['full', 'month_word_head'] as $format) {
                    $rows["$place at $width, $format"] = [$place, $width, $format, $width <= 840 ? 'normal' : 'nowrap'];
                }
            }
        }

        return $rows;
    }

    #[DataProvider('table')]
    public function test_the_term_cell_may_wrap_between_its_parts_in_a_narrow_block_in_both_places_and_never_inside_a_part(string $place, int $width, string $format, string $expected): void
    {
        RentalShopSetting::current()->update(['term_days_place' => $place, 'term_format' => $format]);
        $x = $this->xpath($this->html());

        $cells = $x->query('//div[@data-group="rental"]//td[./span[@class="adm-ord-term-dates"]]');
        $this->assertSame(2, $cells->length);
        foreach ($cells as $td) {
            $classes = preg_split('/\s+/', trim($td->getAttribute('class'))) ?: [];
            $this->assertSame($place === 'inline', in_array('adm-ord-term--inline', $classes, true), 'the class of the cell follows the setting');
            $this->assertSame($expected, $this->whiteSpaceOfTheCell($classes, $width), "$place, block of $width px");
            $this->assertSame(' ', $x->query('./text()', $td)->item(0)->textContent, 'one plain space between the parts, nowhere else to break');
            $this->assertSame(2, $x->query('./span', $td)->length);
            $dates = $x->query('./span[@class="adm-ord-term-dates"]', $td)->item(0)->textContent;
            $this->assertSame($format === 'full', str_contains($dates, '20.08.2026 — 29.08.2026') || str_contains($dates, '03.09.2026 — 12.09.2026'), 'the widest format is the one on the page');
        }
        // the parts never break inside: both stay unbreakable at every width, whatever the cell does
        $this->assertMatchesRegularExpression('~\.adm-ord-term-dates,\s*\.adm-ord-term-days\s*\{\s*white-space:\s*nowrap;~', $this->css());
    }

    public function test_no_rule_forbids_the_wrap_of_the_term_cell_at_any_width(): void
    {
        foreach ([0, 500, 740, 780, 805, 840] as $width) {
            foreach ([['adm-ord-term--inline'], []] as $classes) {
                $this->assertNotSame('nowrap', $this->whiteSpaceOfTheCell($classes, $width), "block of $width px, classes: ".implode(' ', $classes));
            }
        }
    }

    /**
     * The value of `white-space` that the stylesheet gives a `td` with these classes (the term cell: it has the dates span
     * as its child) in a container of this width, by specificity and then order; null when no rule speaks of it.
     */
    private function whiteSpaceOfTheCell(array $classes, int $width): ?string
    {
        $best = null;
        foreach ($this->rules() as $i => [$max, $selector, $body]) {
            if (($max !== null && $width > $max) || ! preg_match('/white-space:\s*([a-z-]+)/', $body, $m)) {
                continue;
            }
            $score = $this->specificityFor($selector, $classes);
            if ($score === null) {
                continue;
            }
            $key = [$score, $i];
            if ($best === null || $key > $best[0]) {
                $best = [$key, $m[1]];
            }
        }

        return $best[1] ?? null;
    }

    /** Specificity (classes counted, :has by its argument) if the last compound of the selector is a td this cell fits, else null. */
    private function specificityFor(string $selector, array $classes): ?int
    {
        $parts = preg_split('/\s+(?![^(]*\))/', trim($selector));
        $last = end($parts);
        if (! preg_match('/^td((?:\.[\w-]+)*)(:has\(> \.adm-ord-term-dates\))?$/', $last, $m)) {
            return null;
        }
        $need = array_filter(explode('.', $m[1]));
        if (array_diff($need, $classes) !== []) {
            return null;
        }

        return count($need) + (isset($m[2]) ? 1 : 0);
    }

    /** @return list<array{?int, string, string}> container max-width (null: none), selector, declarations; in file order */
    private function rules(): array
    {
        $css = preg_replace('!/\*.*?\*/!s', '', $this->css());
        $rules = [];
        preg_match_all('/(@container \(max-width: (\d+)px\)\s*\{)|([^{}@]+)\{([^{}]*)\}|(\})/', $css, $all, PREG_SET_ORDER);
        $max = null;
        foreach ($all as $m) {
            if (($m[1] ?? '') !== '') {
                $max = (int) $m[2];
            } elseif (($m[5] ?? '') !== '') {
                $max = null;
            } else {
                foreach (explode(',', $m[3]) as $selector) {
                    $rules[] = [$max, trim($selector), $m[4]];
                }
            }
        }

        return $rules;
    }

    private function css(): string
    {
        return file_get_contents(resource_path(self::CSS));
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    private function html(): string
    {
        $client = Client::create(['name' => 'Строк Клієнт', 'phone' => '+380501234567', 'phone_key' => '501234567', 'source_site' => 'prokat']);
        $order = Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '3500', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
        $location = Location::firstOrCreate(['code' => 'term-wrap-loc'], ['name' => 'Тест', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        foreach (['2026-08-20', '2026-09-03'] as $from) {
            $booking = RentalBooking::create([
                'pickup_location_id' => $location->id, 'return_location_id' => $location->id, 'order_id' => $order->id, 'catalogue_product_id' => null,
                'quantity' => 1, 'date_from' => $from, 'date_to' => date('Y-m-d', strtotime($from.' +9 days')), 'billed_days' => 9, 'is_weekend' => false,
                'unit_price' => 875, 'total_price' => 1750, 'deposit_amount' => '3800', 'status' => BookingStatus::Returned, 'channel' => 'site',
            ]);
            OrderItem::create([
                'order_id' => $order->id, 'rental_booking_id' => $booking->id, 'kind' => OrderItemKind::Rental,
                'name_snapshot' => 'Намет Denali', 'unit_price' => 875, 'quantity' => 1, 'total_price' => 1750,
            ]);
        }
        $this->actingAs(User::factory()->fullAccess()->create());

        return $this->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }
}
