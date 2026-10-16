<?php

namespace Tests\Feature\Orders\Filament;

use App\Enums\OrderItemsLayout;
use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter as P;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\ViewOrder;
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
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * docs/tasks/P-289-the-lines-of-an-order-as-tiles.md: the "Позиції" block as tiles, chosen per user in
 * `users.order_items_layout` (the table is the default). The tiles show the same facts in the same order as the table,
 * for BOTH layouts from one table of expectations. Pages go over real HTTP.
 *
 * Not provable here: that the tiles are shorter, stand N in a row, light under the pointer, and that no line is drawn by
 * any of the four grid choices. Those are pixels; they were measured in Chromium and the numbers are in the report.
 */
class OrderItemsTilesTest extends TestCase
{
    use RefreshDatabase;

    private const DEFAULT = 'name,quantity,price,sum,term,weekend,prepay,deposit';

    /** The lines of these tests point at no product, so the name carries the badge of P-173; it is a fact of both layouts. */
    private const GONE = P::PRODUCT_GONE;

    private const PERMUTED = 'deposit,term,name,sum,price,quantity,weekend,prepay';

    private function order(): Order
    {
        static $n = 0;
        $n++;
        $client = Client::create(['name' => "Плитка Клієнт {$n}", 'phone' => sprintf('+38068%07d', $n), 'phone_key' => sprintf('68%07d', $n), 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => OrderStatus::Processing, 'channel' => OrderChannel::Phone,
            'currency' => 'UAH', 'total_amount' => '3500', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function rental(Order $order, ?string $from, string $name = 'Намет Denali', ?string $deposit = '3800', ?string $to = null, string $total = '1750'): OrderItem
    {
        $location = Location::firstOrCreate(['code' => 'tile-loc'], ['name' => 'Тест', 'role' => LocationRole::Customer, 'address' => 'Тест', 'is_active' => true]);
        $booking = $from === null ? null : RentalBooking::create([
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id, 'order_id' => $order->id, 'catalogue_product_id' => null,
            'quantity' => 1, 'date_from' => $from, 'date_to' => $to ?? date('Y-m-d', strtotime($from.' +3 days')), 'billed_days' => 2, 'is_weekend' => true,
            'unit_price' => 875, 'total_price' => $total, 'deposit_amount' => $deposit, 'status' => BookingStatus::Returned, 'channel' => 'site',
        ]);

        return OrderItem::create([
            'order_id' => $order->id, 'rental_booking_id' => $booking?->id, 'kind' => OrderItemKind::Rental,
            'name_snapshot' => $name, 'unit_price' => 875, 'quantity' => 1, 'total_price' => $total,
        ]);
    }

    private function sale(Order $order): OrderItem
    {
        return OrderItem::create([
            'order_id' => $order->id, 'rental_booking_id' => null, 'kind' => OrderItemKind::Sale,
            'name_snapshot' => 'Каремат', 'unit_price' => 300, 'quantity' => 2, 'total_price' => 600,
        ]);
    }

    private function user(string $layout = 'table', ?string $columns = null): User
    {
        $user = User::factory()->fullAccess()->create();
        $user->forceFill(['order_items_layout' => $layout] + ($columns === null ? [] : ['order_item_columns' => $columns]))->save();

        return $user;
    }

    private function page(User $user, Order $order): string
    {
        return $this->actingAs($user)->get(OrderResource::getUrl('view', ['record' => $order]))->assertOk()->getContent();
    }

    private function xp(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    private function squash(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace("\u{2807}", '', $text)));
    }

    /**
     * What one group says, line by line, as ["Назва: Намет", "К-сть: 1", ...], read from EITHER layout. A merged cell of the
     * table (a rental line without a booking) and the wide sentence of the tile both read "*: бронювання немає".
     *
     * @return list<list<string>>
     */
    private function facts(string $html, string $group): array
    {
        $xp = $this->xp($html);
        $out = [];
        if ($xp->query('//div[@data-group="'.$group.'"]//table')->length > 0) {
            $heads = [];
            foreach ($xp->query('//div[@data-group="'.$group.'"]//thead/tr/th[position() > 2]') as $th) {
                $heads[] = $this->squash($th->textContent);
            }
            foreach ($xp->query('//div[@data-group="'.$group.'"]//tbody/tr') as $tr) {
                $row = [];
                $i = 0;
                foreach ($xp->query('./td[position() > 2]', $tr) as $td) {
                    $span = (int) ($td->getAttribute('colspan') ?: 1);
                    $row[] = ($span > 1 ? '*' : $heads[$i]).': '.$this->squash($td->textContent);
                    $i += $span;
                }
                $out[] = $row;
            }

            return $out;
        }
        foreach ($xp->query('//div[@data-group="'.$group.'"]//article') as $tile) {
            $row = [];
            foreach ($xp->query('.//dl/div', $tile) as $field) {
                $dt = $xp->query('./dt', $field)->item(0);
                $row[] = ($dt === null ? '*' : $this->squash($dt->textContent)).': '.$this->squash($xp->query('./dd', $field)->item(0)->textContent);
            }
            $out[] = $row;
        }

        return $out;
    }

    private function title(string $html, string $group = 'rental'): string
    {
        return $this->squash($this->xp($html)->query('//div[@data-group="'.$group.'"]/h3')->item(0)->textContent);
    }

    /** One rental line with a booking, a rental line without, one sale line. */
    private function mixed(): Order
    {
        $order = $this->order();
        $this->rental($order, '2020-03-06', 'Намет Denali');
        $this->rental($order, null, 'Рюкзак Osprey', null, null, '900');
        $this->sale($order);

        return $order;
    }

    /** @return array<string, array{string}> */
    public static function layouts(): array
    {
        return ['table' => ['table'], 'tiles' => ['tiles']];
    }

    /**
     * THE TABLE OF EXPECTATIONS, one for both layouts: the same facts, in the user's order, under the same words. The
     * rental line without a booking says "бронювання немає" once, standing where the booking columns stood.
     */
    #[DataProvider('layouts')]
    public function test_both_layouts_say_the_same_facts_in_the_default_order(string $layout): void
    {
        $order = $this->mixed();
        $html = $this->page($this->user($layout), $order);

        $this->assertSame([
            ['Назва: Намет Denali '.self::GONE, 'К-сть: 1', 'Ціна: 875 грн', 'Сума: 1 750 грн', 'Строк: 06.03 — 09.03.2020 (2 дні)', 'Вихідні: так', '30%: 525 грн', 'Застава: 3 800 грн'],
            ['Назва: Рюкзак Osprey '.self::GONE, 'К-сть: 1', 'Ціна: 875 грн', 'Сума: 900 грн', '*: бронювання немає'],
        ], $this->facts($html, 'rental'));
        $this->assertSame([
            ['Назва: Каремат '.self::GONE, 'К-сть: 2', 'Ціна: 300 грн', 'Сума: 600 грн'],
        ], $this->facts($html, 'sale'));
    }

    #[DataProvider('layouts')]
    public function test_both_layouts_follow_the_order_the_owner_gave_the_columns(string $layout): void
    {
        $html = $this->page($this->user($layout, self::PERMUTED), $this->mixed());

        $this->assertSame([
            ['Застава: 3 800 грн', 'Строк: 06.03 — 09.03.2020 (2 дні)', 'Назва: Намет Denali '.self::GONE, 'Сума: 1 750 грн', 'Ціна: 875 грн', 'К-сть: 1', 'Вихідні: так', '30%: 525 грн'],
            ['*: бронювання немає', 'Назва: Рюкзак Osprey '.self::GONE, 'Сума: 900 грн', 'Ціна: 875 грн', 'К-сть: 1', '*: бронювання немає'],
        ], $this->facts($html, 'rental'), 'the booking columns stand apart in this order: the sentence is said where each run stood');
        $this->assertSame([
            ['Назва: Каремат '.self::GONE, 'Сума: 600 грн', 'Ціна: 300 грн', 'К-сть: 2'],
        ], $this->facts($html, 'sale'));
    }

    public function test_the_default_is_the_table_and_a_user_who_never_pressed_the_button_sees_no_tiles(): void
    {
        $user = User::factory()->fullAccess()->create();
        $this->assertSame('table', $user->fresh()->getRawOriginal('order_items_layout'), 'the default of the column');
        $this->assertSame(OrderItemsLayout::Table, $user->fresh()->orderItemsLayout());
        $this->assertSame(OrderItemsLayout::Table, (new User)->orderItemsLayout(), 'a user the column does not reach (not yet migrated) reads the table');

        $html = $this->page($user, $this->mixed());
        $this->assertStringNotContainsString('data-items-layout="tiles"', $html);
        $this->assertStringNotContainsString('adm-ord-tile', str_replace('adm-ord-tiles', '', explode('<style', $html)[0]), 'no tile in the markup of a table user');
        $this->assertStringContainsString('<table class="fi-orders-table">', $html);
        $this->assertStringContainsString('Позиції плиткою', $html, 'the button offers the tiles');
    }

    public function test_the_button_writes_the_user_never_the_order_and_the_page_follows_over_http(): void
    {
        $order = $this->mixed();
        $user = User::factory()->fullAccess()->create();
        $before = $order->fresh()->getAttributes();

        Livewire::actingAs($user)->test(ViewOrder::class, ['record' => $order->getKey()])->callAction('itemsLayout')->assertHasNoActionErrors();
        $this->assertSame('tiles', $user->fresh()->getRawOriginal('order_items_layout'));
        $this->assertSame($before, $order->fresh()->getAttributes(), 'the order is not written');

        $html = $this->page($user->fresh(), $order);
        $this->assertStringContainsString('data-items-layout="tiles"', $html);
        $this->assertStringNotContainsString('<table class="fi-orders-table">', $html);
        $this->assertStringContainsString('Позиції таблицею', $html, 'and now the button offers the way back');

        Livewire::actingAs($user)->test(ViewOrder::class, ['record' => $order->getKey()])->callAction('itemsLayout');
        $this->assertSame('table', $user->fresh()->getRawOriginal('order_items_layout'));
    }

    public function test_the_choice_is_personal(): void
    {
        $order = $this->mixed();
        $this->page($this->user('tiles'), $order);
        $other = $this->page($this->user('table'), $order);

        $this->assertStringNotContainsString('data-items-layout="tiles"', $other);
    }

    public function test_the_tiles_have_no_cells_no_handles_and_none_of_the_classes_the_grid_of_the_lists_matches(): void
    {
        $html = $this->page($this->user('tiles', self::DEFAULT), $this->mixed());
        $xp = $this->xp($html);
        $groups = $xp->query('//div[@data-items-layout="tiles"]');

        $this->assertSame(1, $groups->length);
        foreach (['table', 'th', 'td', 'tr', 'thead'] as $tag) {
            $this->assertSame(0, $xp->query('//div[@data-items-layout="tiles"]//'.$tag)->length, "no <{$tag}> in tiles: the grid of P-286 draws on those");
        }
        $this->assertSame(0, $xp->query('//div[@data-items-layout="tiles"]//*[contains(@class,"adm-ord-colgrip")]')->length, 'no handles of P-283');
        foreach ($xp->query('//div[@data-items-layout="tiles"]//div[@data-group]') as $group) {
            $class = ' '.$group->getAttribute('class').' ';
            foreach (['fi-orders-group', 'adm-rows', 'fi-ta-table'] as $matched) {
                $this->assertStringNotContainsString(' '.$matched.' ', $class, "the group must not carry {$matched}");
            }
        }
    }

    /** The CSS states what the markup relies on: the grid of the lists is never aimed at a tile, and the shade is the variable. */
    public function test_the_stylesheet_does_not_aim_the_grid_at_tiles_and_lights_a_tile_with_the_variable(): void
    {
        $css = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path('css/filament/orders/order-card.css')));
        $base = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path('css/filament/admin-base.css')));

        $this->assertSame(1, preg_match('/\.adm-ord-tile:hover\s*\{\s*background-color:\s*var\(--adm-row-hover\);\s*\}/', $css), 'the tile lights with the variable, no literal');
        $this->assertStringNotContainsString('adm-ord-tile', $base, 'the grid block names no tile');
        $this->assertSame(1, preg_match('/grid-template-columns:\s*repeat\(auto-fit,\s*minmax\(min\(20rem,\s*100%\),\s*1fr\)\)/', $css), 'how many stand in a row is the width, not a number');
        $tiles = substr($css, strpos($css, '.adm-ord-tilegroup {'), strpos($css, '.fi-orders-muted {') - strpos($css, '.adm-ord-tilegroup {'));
        $this->assertGreaterThan(500, strlen($tiles), 'the block of the tiles was found');
        $this->assertSame(0, preg_match('/text-overflow|line-clamp/', $tiles), 'a name is never cut, nor dotted');
    }

    public function test_a_rental_line_without_a_booking_says_so_once_not_four_times(): void
    {
        $order = $this->order();
        $this->rental($order, null, 'Намет без броні', null, null, '900');
        $html = $this->page($this->user('tiles'), $order);

        $this->assertSame(1, substr_count($html, 'бронювання немає'));
        $this->assertSame([['Назва: Намет без броні '.self::GONE, 'К-сть: 1', 'Ціна: 875 грн', 'Сума: 900 грн', '*: бронювання немає']], $this->facts($html, 'rental'));
        foreach (['Строк', 'Вихідні', 'Застава'] as $absent) {
            $this->assertStringNotContainsString('data-field="'.($absent === 'Строк' ? 'term' : ($absent === 'Вихідні' ? 'weekend' : 'deposit')).'"', $html, "no empty field for {$absent}");
        }
    }

    /** P-275, word for word: the days are never added, an unknown deposit is not nought, the count stands beside the sum. */
    public function test_the_closing_strip_keeps_the_rules_of_the_closing_row(): void
    {
        $order = $this->order();
        $this->rental($order, '2020-03-06', 'А', '3300');
        $this->rental($order, '2020-04-06', 'Б', null);
        $this->rental($order, '2020-05-06', 'В', '0');
        $html = $this->page($this->user('tiles'), $order);
        $strip = $this->squash($this->xp($html)->query('//div[@data-items-total]')->item(0)->textContent);

        $this->assertStringContainsString('Застава 3 300 грн (1 без застави)', $strip, 'the unknown deposit is counted in words, not summed as nought');
        $this->assertStringContainsString('Строк 2 дні', $strip, 'the days agree: the value, never 2+2+2');
        $this->assertStringNotContainsString('6 днів', $strip);
        $this->assertSame(1, $this->xp($html)->query('//div[@data-items-total]')->length);

        $table = $this->squash($this->xp($this->page($this->user('table'), $order))->query('//tfoot[@data-items-total]')->item(0)->textContent);
        $this->assertStringContainsString('3 300 грн (1 без застави)', $table);
    }

    public function test_the_strip_says_different_days_when_they_differ_and_unknown_when_all_are_unknown(): void
    {
        $order = $this->order();
        $first = $this->rental($order, '2020-03-06', 'А', null);
        $second = $this->rental($order, '2020-04-06', 'Б', null);
        $second->rentalBooking->update(['billed_days' => 5]);
        $html = $this->page($this->user('tiles'), $order);
        $strip = $this->squash($this->xp($html)->query('//div[@data-items-total]')->item(0)->textContent);

        $this->assertStringContainsString('Строк '.P::TOTAL_DIFFERENT, $strip);
        $this->assertStringContainsString('Застава '.P::DEPOSIT_UNKNOWN, $strip, 'all unknown: the word, not 0 грн');
        $this->assertStringNotContainsString('Застава 0', $strip);
    }

    public function test_one_rental_line_has_no_closing_strip_as_it_has_no_closing_row(): void
    {
        $order = $this->order();
        $this->rental($order, '2020-03-06');
        $this->assertStringNotContainsString('data-items-total', $this->page($this->user('tiles'), $order));
        $this->assertStringNotContainsString('data-items-total', $this->page($this->user('table'), $order));
    }

    /** P-285 `month_word_head`: the table writes the year in the head; a tile has none, so the group's title carries it. */
    public function test_the_year_of_month_word_head_stands_in_the_title_when_it_is_one_for_the_group(): void
    {
        RentalShopSetting::current()->update(['term_format' => RentalShopSetting::TERM_MONTH_WORD_HEAD]);
        $order = $this->order();
        $this->rental($order, '2026-08-20', 'А', '3800', '2026-08-29');
        $this->rental($order, '2026-09-02', 'Б', '3800', '2026-09-05');
        $html = $this->page($this->user('tiles'), $order);

        $this->assertSame('Оренда, 2026 (2)', $this->title($html));
        $this->assertSame(['Строк: 20-29 серпня (2 дні)', 'Строк: 2-5 вересня (2 дні)'], array_map(fn ($row) => $row[4], $this->facts($html, 'rental')));

        $table = $this->page($this->user('table'), $order);
        $this->assertStringContainsString('Строк, 2026', $table, 'the table keeps the year in its head');
    }

    public function test_when_the_years_differ_the_title_takes_none_and_every_tile_writes_its_own(): void
    {
        RentalShopSetting::current()->update(['term_format' => RentalShopSetting::TERM_MONTH_WORD_HEAD]);
        $order = $this->order();
        $this->rental($order, '2023-12-20', 'А', '3800', '2023-12-29');
        $this->rental($order, '2024-01-10', 'Б', '3800', '2024-01-12');
        $html = $this->page($this->user('tiles'), $order);

        $this->assertSame('Оренда (2)', $this->title($html));
        $this->assertStringNotContainsString('data-group-year', $html);
        $terms = array_map(fn ($row) => $row[4], $this->facts($html, 'rental'));
        $this->assertStringContainsString('2023', $terms[0]);
        $this->assertStringContainsString('2024', $terms[1]);
    }

    public function test_the_year_is_not_added_to_the_title_in_any_other_format(): void
    {
        $order = $this->order();
        $this->rental($order, '2026-08-20', 'А', '3800', '2026-08-29');
        $html = $this->page($this->user('tiles'), $order);

        $this->assertSame('Оренда (1)', $this->title($html));
        $this->assertStringContainsString('2026', $this->facts($html, 'rental')[0][4]);
    }

    public function test_a_shared_term_is_said_once_in_the_title_and_the_year_is_not_said_twice(): void
    {
        RentalShopSetting::current()->update(['term_format' => RentalShopSetting::TERM_MONTH_WORD_HEAD, 'term_repeat' => RentalShopSetting::REPEAT_ONCE]);
        $order = $this->order();
        $this->rental($order, '2026-08-20', 'А', '3800', '2026-08-29');
        $this->rental($order, '2026-08-20', 'Б', '3800', '2026-08-29');
        $html = $this->page($this->user('tiles'), $order);

        $this->assertSame('Оренда (2) · 20-29 серпня 2026', $this->title($html));
        $this->assertStringNotContainsString('data-field="term"', $html);
    }

    #[DataProvider('layouts')]
    public function test_an_empty_group_stays_and_costs_one_line(string $layout): void
    {
        $order = $this->order();
        $this->rental($order, '2020-03-06');
        $html = $this->page($this->user($layout), $order);
        $xp = $this->xp($html);

        $this->assertSame('Продаж (0)', $this->title($html, 'sale'));
        $this->assertStringContainsString('Позицій немає.', $this->squash($xp->query('//div[@data-group="sale"]')->item(0)->textContent));
        $this->assertTrue($xp->query('//div[@data-group="sale"]')->item(0)->hasAttribute('data-group-empty'));
        $this->assertFalse($xp->query('//div[@data-group="rental"]')->item(0)->hasAttribute('data-group-empty'));
    }

    public function test_the_stylesheet_puts_the_empty_group_on_one_line_in_both_layouts(): void
    {
        $css = preg_replace('!/\*.*?\*/!s', '', file_get_contents(resource_path('css/filament/orders/order-card.css')));

        $this->assertSame(1, preg_match('/\.fi-orders-group\[data-group-empty\],\s*\.adm-ord-tilegroup\[data-group-empty\]\s*\{[^}]*display:\s*flex;[^}]*align-items:\s*baseline;/', $css));
        $this->assertSame(1, preg_match('/\.fi-orders-group\[data-group-empty\] \.fi-orders-group-title,[^{]*\.adm-ord-tilegroup\[data-group-empty\] > p\s*\{\s*margin:\s*0;/', $css));
    }

    public function test_a_name_of_ninety_two_characters_is_neither_cut_nor_dotted(): void
    {
        $name = str_repeat('Намет чотиримісний тунельний ', 3).'Denali XL pro';
        $name = mb_substr($name, 0, 92);
        $this->assertSame(92, mb_strlen($name));
        $order = $this->order();
        $this->rental($order, '2020-03-06', $name);
        $html = $this->page($this->user('tiles'), $order);

        $this->assertSame('Назва: '.trim($name).' '.self::GONE, $this->facts($html, 'rental')[0][0]);
        $this->assertStringNotContainsString('…', $html);
    }

    public function test_the_tiles_keep_the_tones_of_the_dates_and_the_number_of_the_line(): void
    {
        $order = $this->order();
        $this->rental($order, '2020-03-06', 'А');
        $this->rental($order, '2020-03-10', 'Б');
        $html = $this->page($this->user('tiles'), $order);
        $xp = $this->xp($html);

        $this->assertSame(1, $xp->query('//article[1]//div[@data-field="term"][contains(@class,"adm-ord-dates--1")]')->length);
        $this->assertSame(1, $xp->query('//article[2]//div[@data-field="term"][contains(@class,"adm-ord-dates--2")]')->length);
        $this->assertSame('1', $this->squash($xp->query('//article[1]//*[@data-tile-no]')->item(0)->textContent));
        $this->assertSame('2', $this->squash($xp->query('//article[2]//*[@data-tile-no]')->item(0)->textContent));
    }

    public function test_the_page_says_where_the_order_of_the_fields_is_changed(): void
    {
        $html = $this->page($this->user('tiles'), $this->mixed());
        $this->assertStringContainsString(e(P::TILES_ORDER_NOTE), $html, 'in the folded panel under the tiles and in the tooltip of the button');
        $this->assertStringContainsString('data-tiles-order-note', $html);
        $this->assertStringNotContainsString('data-tiles-order-note', $this->page($this->user('table'), $this->mixed()), 'the table has the handles and needs no note');
    }

    public function test_the_list_of_orders_always_draws_the_table(): void
    {
        $order = $this->mixed();
        $html = $this->actingAs($this->user('tiles'))->get(OrderResource::getUrl('index').'?order='.$order->id)->assertOk()->getContent();

        $this->assertStringContainsString('<table class="fi-orders-table">', $html);
        $this->assertStringNotContainsString('data-items-layout="tiles"', $html);
    }
}
