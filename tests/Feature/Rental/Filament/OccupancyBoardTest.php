<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-102: the occupancy board. Models by days, taken out of available, from bookings only.
 * It shows a conflict and never refuses; it writes nothing.
 */
class OccupancyBoardTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private Location $location;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->orderId = $this->realOrderId();
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function product(string $slug = 'tent-a'): CatalogueProduct
    {
        return CatalogueProduct::firstOrCreate(['slug' => $slug], ['max_quantity' => 5, 'servicing_days' => 1]);
    }

    private function booking(CatalogueProduct $product, string $from, string $to, int $quantity, BookingStatus $status = BookingStatus::Paid): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => $product->id,
            'quantity' => $quantity, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function unit(CatalogueProduct $product, string $inventoryNo, FleetUnitStatus $status = FleetUnitStatus::Ready): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => $inventoryNo, 'size' => null,
            'current_location_id' => $this->location->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function board(string $from = '2026-10-04', int $days = 7)
    {
        return Livewire::test(OccupancyBoard::class)->set('from', $from)->set('days', $days);
    }

    public function test_a_known_booking_shows_taken_out_of_available_on_its_days_only(): void
    {
        $tent = $this->product();
        $this->unit($tent, 'T-1');
        $this->unit($tent, 'T-2');
        $this->unit($tent, 'T-3');
        $this->booking($tent, '2026-10-05', '2026-10-07', 2);

        $row = collect(app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-04'), 7))->firstWhere('product_id', $tent->id);

        $this->assertSame(3, $row['units']);
        $loads = array_map(fn ($c) => $c['load'], $row['cells']);
        $this->assertSame(
            ['2026-10-04' => 0, '2026-10-05' => 2, '2026-10-06' => 2, '2026-10-07' => 2, '2026-10-08' => 0, '2026-10-09' => 0, '2026-10-10' => 0],
            $loads,
            'both ends of the period are inclusive, the days around it are empty'
        );

        $this->board()->assertSeeHtml('<span class="occ-load">2</span>/<span class="occ-den" data-denominator="3">3</span>');
    }

    public function test_cancelled_and_written_off_do_not_count_and_returned_does(): void
    {
        $tent = $this->product();
        $this->unit($tent, 'T-1');
        $this->unit($tent, 'T-2', FleetUnitStatus::WrittenOff);
        $this->booking($tent, '2026-10-05', '2026-10-05', 1, BookingStatus::Cancelled);
        $this->booking($tent, '2026-10-05', '2026-10-05', 1, BookingStatus::Returned);

        $row = collect(app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-05'), 1))->firstWhere('product_id', $tent->id);

        $this->assertSame(1, $row['units'], 'the written-off unit is not available');
        $this->assertSame(1, $row['cells']['2026-10-05']['load'], 'cancelled is not counted, returned is');
    }

    public function test_an_overbooked_cell_is_visible_and_names_its_bookings(): void
    {
        $tent = $this->product();
        $this->unit($tent, 'T-1');
        $a = $this->booking($tent, '2026-10-05', '2026-10-06', 1);
        $b = $this->booking($tent, '2026-10-06', '2026-10-08', 1, BookingStatus::Verbal);
        $other = $this->product('other');
        $this->booking($other, '2026-10-06', '2026-10-06', 1);

        $page = $this->board();
        $page->assertSeeHtml('data-over="1"');

        $row = collect(app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-04'), 7))->firstWhere('product_id', $tent->id);
        $this->assertTrue($row['cells']['2026-10-06']['over']);
        $this->assertFalse($row['cells']['2026-10-05']['over'], 'one booking of one unit is not over');
        $this->assertSame([$a->id, $b->id], $row['cells']['2026-10-06']['booking_ids']);

        $page->call('select', $tent->id, '2026-10-06')
            ->assertSeeHtml('data-occ="detail"')
            ->assertSeeHtml('<td>#'.$a->id.'</td>')
            ->assertSeeHtml('<td>#'.$b->id.'</td>')
            ->assertDontSeeHtml('<td>#'.collect(RentalBooking::where('catalogue_product_id', $other->id)->pluck('id'))->first().'</td>');
    }

    public function test_the_board_writes_nothing_and_has_no_route_that_does(): void
    {
        $tent = $this->product();
        $this->unit($tent, 'T-1');
        $this->booking($tent, '2026-10-05', '2026-10-06', 2);
        $snapshot = fn () => [
            DB::table('rental_bookings')->get()->toJson(),
            DB::table('fleet_units')->get()->toJson(),
            DB::table('occupancies')->count(),
            DB::table('orders')->get()->toJson(),
        ];
        $before = $snapshot();

        $this->board()->call('select', $tent->id, '2026-10-05')->call('close')->set('busy', true);
        $this->get(OccupancyBoard::getUrl())->assertOk();

        $this->assertSame($before, $snapshot());

        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'occupancy-board'));
        $this->assertNotEmpty($routes);
        foreach ($routes as $route) {
            $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
        }

        $methods = collect((new \ReflectionClass(OccupancyBoard::class))->getMethods(\ReflectionMethod::IS_PUBLIC))
            ->filter(fn ($m) => $m->class === OccupancyBoard::class)->map->getName()->all();
        foreach ($methods as $name) {
            $this->assertDoesNotMatchRegularExpression('/^(save|create|update|delete|store|assign|cancel)/i', $name);
        }
    }

    public function test_the_board_says_in_words_that_only_bookings_are_shown(): void
    {
        $this->board()
            ->assertSee(OccupancyBoard::NOT_SHOWN)
            ->assertSee('лише бронювання')
            ->assertSee('Транзит Новою Поштою')
            ->assertSee('обслуговування')
            ->assertSee('переміщення')
            ->assertSee('таблиця зайнятості містить лише видані одиниці');
    }

    public function test_a_model_without_units_shows_taken_and_an_empty_denominator_not_zero(): void
    {
        $tent = $this->product();
        $this->booking($tent, '2026-10-05', '2026-10-05', 2);

        $row = collect(app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-05'), 1))->firstWhere('product_id', $tent->id);
        $this->assertNull($row['units']);
        $this->assertFalse($row['cells']['2026-10-05']['over'], 'with no known fleet there is nothing to exceed');

        $this->board('2026-10-05', 7)
            ->assertSeeHtml('<span class="occ-load">2</span>/<span class="occ-den" data-denominator=""></span>')
            ->assertSeeHtml('data-units=""')
            ->assertDontSeeHtml('data-denominator="0"')
            ->assertDontSeeHtml('data-units="0"');
    }

    public function test_only_models_with_bookings_or_units_are_on_the_board(): void
    {
        $withBooking = $this->product('a');
        $withUnit = $this->product('b');
        $this->product('c');
        $this->booking($withBooking, '2026-01-01', '2026-01-02', 1);
        $this->unit($withUnit, 'B-1');

        $rows = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-04'), 7);
        $this->assertEqualsCanonicalizing([$withBooking->id, $withUnit->id], array_column($rows, 'product_id'));

        $busy = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-04'), 7, onlyBusy: true);
        $this->assertSame([], $busy);
    }

    public function test_the_number_of_queries_does_not_depend_on_days_or_models(): void
    {
        $count = function (callable $run): int {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $run();

            return $n;
        };

        $one = $this->product('m-0');
        $this->unit($one, 'M-0');
        $this->booking($one, '2026-10-05', '2026-10-06', 1);
        $small = $count(fn () => app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-04'), 1));

        for ($i = 1; $i <= 25; $i++) {
            $p = $this->product("m-{$i}");
            if ($i % 2) {
                $this->unit($p, "M-{$i}");
            }
            $this->booking($p, '2026-10-0'.(1 + $i % 8), '2026-10-1'.($i % 9), 1 + $i % 3);
        }
        $large = $count(fn () => app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'), 62));

        $this->assertSame($small, $large);
        $this->assertSame(5, $large);

        $page = fn (int $days) => $count(fn () => $this->board('2026-10-01', $days));
        $this->assertSame($page(7), $page(62), 'the page too: 7 days and 62 days cost the same');
    }

    public function test_a_cell_detail_joins_orders_without_ambiguity(): void
    {
        $tent = $this->product();
        $this->booking($tent, '2026-10-05', '2026-10-05', 1);

        $rows = app(OccupancyGrid::class)->bookingsOn($tent->id, CarbonImmutable::parse('2026-10-05'));

        $this->assertCount(1, $rows);
        $this->assertSame($this->orderId, (int) $rows[0]->order_id);
        $this->assertSame('paid', $rows[0]->status->value);
    }

    public function test_with_the_role_the_page_opens_and_without_it_it_does_not(): void
    {
        $this->assertTrue(OccupancyBoard::canAccess());
        $this->get(OccupancyBoard::getUrl())->assertOk();

        foreach ([User::factory()->staff()->create(), User::factory()->staff()->create(['role' => 'catalogue_only'])] as $user) {
            $this->actingAs($user);
            $this->assertFalse(OccupancyBoard::canAccess());
            $this->get(OccupancyBoard::getUrl())->assertForbidden();
            Livewire::test(OccupancyBoard::class)->assertForbidden();
        }
    }
}
