<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-177: a cell of the board shows whose booking it is (hover card) and opens the order in a panel on
 * the right, without leaving the board. Names only in the hover card; the phone is for the panel.
 */
class BoardCellOrderTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '0507770011';

    private const PHONE_SHOWN = '050 777-00-11';

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    /** @return array{0: int, 1: int} order id, client id */
    private function order(string $client, int $number, string $status = 'request'): array
    {
        $clientId = DB::table('clients')->insertGetId(['name' => $client, 'phone' => self::PHONE, 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $orderId = DB::table('orders')->insertGetId([
            'site' => 'prokat', 'customer_id' => $clientId, 'number' => $number, 'status' => $status, 'channel' => 'phone',
            'currency' => 'UAH', 'total_amount' => 1500, 'discount_amount' => 0, 'shipping_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$orderId, $clientId];
    }

    private function booking(CatalogueProduct $p, int $orderId, string $from, string $to, int $qty = 1, BookingStatus $status = BookingStatus::Paid): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $orderId, 'catalogue_product_id' => $p->id, 'quantity' => $qty, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1, 'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function unit(CatalogueProduct $p, string $no): FleetUnit
    {
        return FleetUnit::create(['catalogue_product_id' => $p->id, 'inventory_no' => $no, 'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01']);
    }

    private function issue(RentalBooking $b, FleetUnit $u): void
    {
        Occupancy::create(['catalogue_product_id' => $u->catalogue_product_id, 'fleet_unit_id' => $u->id, 'location_id' => $this->location->id, 'cause' => OccupancyCause::Booking, 'booking_id' => $b->id, 'planned_from' => $b->date_from, 'planned_to' => $b->date_to, 'actual_from' => now()]);
    }

    private function tent(): CatalogueProduct
    {
        return CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function board()
    {
        return Livewire::test(OccupancyBoard::class)->set('month', '2026-10');
    }

    private function cssRule(string $selector): array
    {
        $css = preg_replace('~/\*.*?\*/~s', '', file_get_contents(resource_path('css/filament/rental/occupancy-board.css')));
        $this->assertGreaterThan(0, preg_match_all('~(?:^|(?<=\}))\s*'.preg_quote($selector, '~').'\s*\{([^}]*)\}~', $css, $found), "the rule `$selector` must exist");
        $rule = [];
        foreach ($found[1] as $body) {
            foreach (array_filter(array_map('trim', explode(';', $body))) as $d) {
                [$k, $v] = array_map('trim', explode(':', $d, 2));
                $rule[$k] = $v;
            }
        }

        return $rule;
    }

    public function test_the_hover_card_of_a_booking_cell_names_order_client_dates_status_quantity_and_unit(): void
    {
        $tent = $this->tent();
        $unit = $this->unit($tent, 'T-7');
        [$orderId] = $this->order('Іван Петренко', 50123);
        $b = $this->booking($tent, $orderId, '2026-10-05', '2026-10-08', 2);
        $this->issue($b, $unit);

        $html = $this->board()->html();

        // The cell names its booking and its unit; the card text is cut from the source of that booking.
        $this->assertMatchesRegularExpression('~<td[^>]*data-booking="'.$b->id.'"[^>]*data-tip="'.$b->id.'"[^>]*data-tip-unit="T-7"~', $html);
        $this->assertMatchesRegularExpression('~data-tip-src="'.$b->id.'">.*?Замовлення[^<]*50123.*?Іван Петренко.*?05\.10 – 08\.10.*?paid.*?2 шт~s', $html);
    }

    public function test_a_lane_cell_lists_all_its_bookings_in_the_hover_card(): void
    {
        $tent = $this->tent();
        [$o1] = $this->order('Перший Клієнт', 50124);
        [$o2] = $this->order('Другий Клієнт', 50125);
        $a = $this->booking($tent, $o1, '2026-10-06', '2026-10-06');
        $b = $this->booking($tent, $o2, '2026-10-06', '2026-10-07', 1, BookingStatus::Verbal);

        $html = $this->board()->html();

        $this->assertMatchesRegularExpression('~data-lane="2"[^>]*data-tip="'.$a->id.','.$b->id.'"[^>]*data-tip-unit="без речі"~', $html);
        $this->assertMatchesRegularExpression('~data-tip-src="'.$a->id.'">.*?Перший Клієнт~s', $html);
        $this->assertMatchesRegularExpression('~data-tip-src="'.$b->id.'">.*?Другий Клієнт~s', $html);
    }

    public function test_no_phone_is_in_the_hover_card_nor_anywhere_on_the_board_until_a_cell_is_opened(): void
    {
        $tent = $this->tent();
        [$orderId] = $this->order('Іван Петренко', 50123);
        $this->booking($tent, $orderId, '2026-10-05', '2026-10-08');

        $board = $this->board();
        foreach ([self::PHONE, self::PHONE_SHOWN, '380507770011'] as $phone) {
            $board->assertDontSeeHtml($phone);
        }
        $this->assertStringNotContainsString(self::PHONE, json_encode(app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'))), 'the grid data itself carries no phone');

        $board->call('select', $tent->id, '2026-10-06')->assertSeeHtml(self::PHONE_SHOWN);
    }

    public function test_the_links_are_real_hrefs_over_http_and_in_the_panel(): void
    {
        $tent = $this->tent();
        [$orderId] = $this->order('Іван Петренко', 50123);
        $this->booking($tent, $orderId, '2026-10-05', '2026-10-08');
        $href = OccupancyBoard::orderUrl($orderId);
        $this->assertStringEndsWith('/admin/orders/'.$orderId, $href);

        $this->get(OccupancyBoard::getUrl(['month' => '2026-10']))->assertOk()
            ->assertSee('<a class="occ-tip-link" data-occ-open href="'.$href.'">', false);

        $this->board()->call('select', $tent->id, '2026-10-06')
            ->assertSeeHtml('data-occ="order-link" href="'.$href.'"');
    }

    public function test_the_panel_shows_order_and_client_and_the_old_table_above_the_board_is_gone(): void
    {
        $tent = $this->tent();
        [$orderId] = $this->order('Іван Петренко', 50123, 'request');
        $this->booking($tent, $orderId, '2026-10-05', '2026-10-08', 2);

        $html = $this->board()->call('select', $tent->id, '2026-10-06')->html();

        $this->assertSame(1, substr_count($html, 'data-occ="detail"'), 'one panel, not two');
        $this->assertStringContainsString('<aside class="occ-panel"', $html);
        $this->assertStringNotContainsString('occ-detail-table', $html, 'the table that stood above the board is gone');
        $this->assertStringNotContainsString('<th>Видані одиниці</th>', $html);
        $this->assertMatchesRegularExpression('~data-occ="detail-client">Іван Петренко~', $html);
        $this->assertStringContainsString('Відкрити замовлення', $html);
        // The panel lies over the page: it is fixed, so the grid beneath is neither pushed nor rebuilt.
        $this->assertSame('fixed', $this->cssRule('.occ-panel')['position']);
        $this->assertSame('fixed', $this->cssRule('.occ-tip')['position'], 'the hover card is not inside the scroll box that would clip it');
        $this->assertLessThan(strpos($html, 'class="occ-scroll"'), strpos($html, 'data-occ="tip"'), 'the card stands outside the scroll box, before it');
    }

    public function test_opening_a_cell_costs_two_queries_whatever_the_number_of_orders_in_it(): void
    {
        $tent = $this->tent();
        for ($i = 0; $i < 6; $i++) {
            [$o] = $this->order('Клієнт '.$i, 50200 + $i);
            $this->booking($tent, $o, '2026-10-06', '2026-10-07');
        }
        $count = function (callable $run): int {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $run();

            return $n;
        };
        $page = $this->board();
        $closed = $count(fn () => $page->call('close'));
        $open = $count(fn () => $page->call('select', $tent->id, '2026-10-06'));

        // One for the bookings with their orders and clients (joined), one for the owner's status labels, the
        // same source the order card reads (P-91, scoped: once per request). Neither grows with the orders in the cell.
        $this->assertSame(2, $open - $closed, 'six orders and six clients in the panel: two extra queries, not twelve');
    }
}
