<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Fleet\BoardMarks;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-105 (P-102 before it): the occupancy board as the sheet reads. A column is a unit, a row a day,
 * a month at a time. It shows a conflict and never refuses; it writes nothing.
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

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->orderId = $this->realOrderId();
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function product(string $slug = 'tent-a'): CatalogueProduct
    {
        return CatalogueProduct::firstOrCreate(['slug' => $slug], ['servicing_days' => 1, 'tracks_units' => true]);
    }

    /** P-107: a model that is counted, not tracked unit by unit; `$capacity` null means unknown. */
    private function counted(string $slug, ?int $capacity): CatalogueProduct
    {
        return CatalogueProduct::create(['slug' => $slug, 'servicing_days' => 1, 'tracks_units' => false, 'fleet_capacity' => $capacity]);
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

    private function unit(CatalogueProduct $product, string $inventoryNo, FleetUnitStatus $status = FleetUnitStatus::Ready, ?string $note = null): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => $inventoryNo, 'condition_note' => $note,
            'current_location_id' => $this->location->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    /** What the manager does at issue: the booking gets a thing. */
    private function issue(RentalBooking $booking, FleetUnit $unit): void
    {
        Occupancy::create([
            'catalogue_product_id' => $unit->catalogue_product_id, 'fleet_unit_id' => $unit->id,
            'location_id' => $this->location->id, 'cause' => OccupancyCause::Booking, 'booking_id' => $booking->id,
            'planned_from' => $booking->date_from, 'planned_to' => $booking->date_to, 'actual_from' => now(),
        ]);
    }

    private function category(string $name, ?CatalogueCategory $parent = null): CatalogueCategory
    {
        $c = CatalogueCategory::create(['parent_id' => $parent?->id, 'sort' => 1, 'is_active' => true, 'slug' => str($name)->slug()->toString() ?: 'c'.random_int(1, 99999)]);
        CatalogueCategoryTranslation::create(['catalogue_category_id' => $c->id, 'locale' => 'ru', 'name' => $name]);

        return $c;
    }

    private function inCategory(CatalogueProduct $product, CatalogueCategory $category): void
    {
        $product->categories()->attach($category->id);
        $product->update(['catalogue_category_id' => $category->id]);
    }

    private function board(string $month = '2026-10')
    {
        return Livewire::test(OccupancyBoard::class)->set('month', $month);
    }

    private function model(string $month, CatalogueProduct $product, ?int $category = null): array
    {
        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse($month.'-01'), $category === null ? [] : [$category]);

        return collect($grid['groups'])->flatMap(fn ($g) => $g['models'])->firstWhere('product_id', $product->id);
    }

    public function test_the_month_is_whole_one_unit_per_column_one_day_per_row_and_you_can_move_between_months(): void
    {
        $tent = $this->product();
        $a = $this->unit($tent, 'T-1');
        $this->unit($tent, 'T-2');
        $b = $this->booking($tent, '2026-10-05', '2026-10-07', 1);
        $this->issue($b, $a);

        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-17'));
        $this->assertCount(31, $grid['dates']);
        $this->assertSame('2026-10-01', $grid['dates'][0]);
        $this->assertSame('2026-10-31', $grid['dates'][30]);

        $model = $this->model('2026-10', $tent);
        $this->assertSame(['T-1', 'T-2'], array_column($model['columns'], 'inventory_no'), 'one column per unit');
        $t1 = $model['columns'][0]['cells'];
        $this->assertSame(['2026-10-05', '2026-10-06', '2026-10-07'], array_keys($t1), 'both ends inclusive');
        $this->assertSame([], $model['columns'][1]['cells']);

        $page = $this->board();
        $page->assertSeeHtml('data-date="2026-10-01"')->assertSeeHtml('data-date="2026-10-31"')->assertDontSeeHtml('data-date="2026-11-01"');
        $page->assertSee('жовтень 2026');
        $this->board('2026-11')->assertSeeHtml('data-date="2026-11-30"')->assertDontSeeHtml('data-date="2026-10-31"')->assertSee('листопад 2026');
        $this->assertStringContainsString('month=2026-11', $page->instance()->monthUrl(1));
        $this->assertStringContainsString('month=2026-09', $page->instance()->monthUrl(-1));
        $this->assertStringContainsString('month=2027-01', $this->board('2026-12')->instance()->monthUrl(1), 'December rolls into the next year');
    }

    public function test_columns_are_grouped_by_category_and_the_count_of_units_is_over_the_model(): void
    {
        $tents = $this->category('3-местные');
        $bags = $this->category('Спальники');
        $a = $this->product('tent-a');
        $this->inCategory($a, $tents);
        $b = $this->product('bag-b');
        $this->inCategory($b, $bags);
        $this->unit($a, 'T-1');
        $this->unit($a, 'T-2');
        $this->unit($a, 'T-3');
        $this->unit($a, 'T-4', FleetUnitStatus::WrittenOff);
        $this->unit($b, 'S-1');

        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'));
        $this->assertSame(['3-местные', 'Спальники'], array_column($grid['groups'], 'name'));
        $model = $this->model('2026-10', $a);
        $this->assertSame(3, $model['units'], 'the written-off unit is not in the count');
        $this->assertCount(4, $model['columns'], 'but it keeps its column');

        $this->board()
            ->assertSeeHtml('data-occ="band">3-местные</th>')
            ->assertSeeHtml('data-occ="band">Спальники</th>')
            ->assertSeeHtml('data-units="3" data-mode="tracked" title="Одиниці моделі, крім списаних">Одиниць: 3</th>')
            ->assertSeeHtml('data-units="1" data-mode="tracked" title="Одиниці моделі, крім списаних">Одиниць: 1</th>');
    }

    public function test_the_head_cell_label_is_ukrainian_and_the_explanation_quotes_the_same_word(): void
    {
        $tent = $this->product();
        $this->unit($tent, 'T-1');
        // P-156: the explanation is folded by default; this test is about its words.
        auth()->user()->forceFill(['board_notes_open' => true])->save();

        $page = $this->board();
        $page->assertSeeHtml('>Одиниць: 1</th>')
            ->assertSee('«Одиниць» — одиниці моделі, крім списаних')
            ->assertSee('«невідомо» означає')
            ->assertDontSee('Кол-во')
            ->assertDontSee('Кол-во', false);
    }

    public function test_the_category_filter_brings_the_subcategories(): void
    {
        $parent = $this->category('Палатки');
        $child = $this->category('Кемпинговые', $parent);
        $other = $this->category('Рюкзаки');
        $a = $this->product('a');
        $this->inCategory($a, $child);
        $b = $this->product('b');
        $this->inCategory($b, $other);
        $this->unit($a, 'A-1');
        $this->unit($b, 'B-1');

        $ids = fn (?int $c) => collect(app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'), $c === null ? [] : [$c])['groups'])->flatMap(fn ($g) => $g['models'])->pluck('product_id')->all();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $ids(null));
        $this->assertSame([$a->id], $ids($parent->id), 'the parent includes the child');
        $this->assertSame([$b->id], $ids($other->id));

        $this->board()->set('categories', [(string) $parent->id])->assertSeeHtml('data-occ="band">Кемпинговые</th>')->assertDontSeeHtml('data-occ="band">Рюкзаки</th>');
    }

    public function test_the_weekend_is_marked_on_a_known_date(): void
    {
        $this->unit($this->product(), 'T-1');
        $html = $this->board()->html();

        $this->assertMatchesRegularExpression('/<th class="occ-date[^"]*occ-wk[^"]*" data-weekend="1">\s*03\.10 сб/', $html, '2026-10-03 is a saturday');
        $this->assertMatchesRegularExpression('/<th class="occ-date[^"]*occ-wk[^"]*" data-weekend="1">\s*04\.10 нд/', $html, '2026-10-04 is a sunday');
        $this->assertMatchesRegularExpression('/<th class="occ-date\s*" data-weekend="0">\s*05\.10 пн/', $html, 'monday is not');
        $this->assertMatchesRegularExpression('/<tr data-date="2026-10-03">.*?<td class="occ-cell occ-wk/s', $html, 'the empty cells of the row are tinted too');
    }

    public function test_a_booking_is_a_strip_with_z_and_s_on_its_ends_and_neighbours_differ_in_colour(): void
    {
        $tent = $this->product();
        $a = $this->unit($tent, 'T-1');
        $b1 = $this->booking($tent, '2026-10-05', '2026-10-07', 1);
        $b2 = $this->booking($tent, '2026-10-08', '2026-10-10', 1);
        $b3 = $this->booking($tent, '2026-10-12', '2026-10-12', 1);
        foreach ([$b1, $b2, $b3] as $b) {
            $this->issue($b, $a);
        }

        $cells = $this->model('2026-10', $tent)['columns'][0]['cells'];
        $this->assertTrue($cells['2026-10-05']['start']);
        $this->assertFalse($cells['2026-10-05']['end']);
        $this->assertFalse($cells['2026-10-06']['start'] || $cells['2026-10-06']['end'], 'the middle has no letter');
        $this->assertTrue($cells['2026-10-07']['end']);
        $this->assertTrue($cells['2026-10-12']['start'] && $cells['2026-10-12']['end'], 'a one-day booking has both');
        $this->assertNotSame($cells['2026-10-07']['colour'], $cells['2026-10-08']['colour'], 'touching bookings never share a colour');
        $this->assertNotSame($cells['2026-10-10']['colour'], $cells['2026-10-12']['colour']);

        $html = $this->board()->html();
        $this->assertSame(3, substr_count($html, 'data-occ="start"'));
        $this->assertSame(3, substr_count($html, 'data-occ="end"'));
        $this->assertMatchesRegularExpression('/<td class="[^"]*occ-bk occ-c'.$cells['2026-10-07']['colour'].'[^"]* occ-end[^>]*data-booking="'.$b1->id.'"/', $html);
        $this->assertMatchesRegularExpression('/<td class="[^"]*occ-bk occ-c'.$cells['2026-10-08']['colour'].'[^"]* occ-start[^>]*data-booking="'.$b2->id.'"/', $html);
    }

    public function test_neighbours_in_a_column_differ_even_when_the_palette_wraps_onto_the_same_colour(): void
    {
        $tent = $this->product();
        $a = $this->unit($tent, 'T-1');
        $first = $this->booking($tent, '2026-10-01', '2026-10-01', 1);
        for ($d = 2; $d <= 6; $d++) {
            $this->booking($tent, "2026-10-0{$d}", "2026-10-0{$d}", 1);
        }
        $seventh = $this->booking($tent, '2026-10-20', '2026-10-20', 1);
        $this->issue($first, $a);
        $this->issue($seventh, $a);

        $cells = $this->model('2026-10', $tent)['columns'][0]['cells'];
        $this->assertNotSame($cells['2026-10-01']['colour'], $cells['2026-10-20']['colour'], 'the seventh booking would wrap onto the first one colour; the column still tells them apart');
    }

    public function test_a_verbal_booking_is_marked_uz_and_a_paid_one_is_not(): void
    {
        $tent = $this->product();
        $a = $this->unit($tent, 'T-1');
        $b = $this->unit($tent, 'T-2');
        $this->issue($this->booking($tent, '2026-10-05', '2026-10-06', 1, BookingStatus::Verbal), $a);
        $this->issue($this->booking($tent, '2026-10-05', '2026-10-06', 1, BookingStatus::Paid), $b);

        $cells = $this->model('2026-10', $tent)['columns'];
        $this->assertTrue($cells[0]['cells']['2026-10-05']['verbal']);
        $this->assertFalse($cells[1]['cells']['2026-10-05']['verbal']);

        $html = $this->board()->html();
        $this->assertSame(2, substr_count($html, 'data-occ="verbal"'), 'УБ on the two days of the verbal booking, nowhere on the paid one');
        $this->assertSame(2, preg_match_all('/<td class="[^"]*occ-verbal[^"]*"/', $html));
        $this->assertStringContainsString('УБ', $html);
    }

    public function test_every_unit_state_takes_its_column_and_shows_its_reason(): void
    {
        $this->travelTo('2026-10-15');
        $tent = $this->product();
        $states = [
            'cleaning' => [FleetUnitStatus::Cleaning, 'ЧИСТ', 'чистка', 'після походу'],
            'recompleting' => [FleetUnitStatus::Recompleting, 'ДОУК', 'доукомплектація', 'немає кілочків'],
            'repair' => [FleetUnitStatus::Repair, 'РЕМОНТ', 'ремонт', 'порвана тента'],
            'written_off' => [FleetUnitStatus::WrittenOff, 'СПИС', 'списано', 'продано'],
        ];
        foreach ($states as $key => [$status, , , $note]) {
            $this->unit($tent, strtoupper($key), $status, $note);
        }
        $this->unit($tent, 'READY');

        $model = $this->model('2026-10', $tent);
        $this->assertCount(5, $model['columns'], 'every unit keeps a column, the written-off one too');
        $by = collect($model['columns'])->keyBy('inventory_no');
        foreach ($states as $key => [, $word, $label, $note]) {
            $cells = $by[strtoupper($key)]['cells'];
            $this->assertArrayNotHasKey('2026-10-14', $cells, 'with no event the state is painted from today');
            $this->assertSame('state', $cells['2026-10-15']['kind'], $key);
            $this->assertSame($key, $cells['2026-10-31']['state']);
            $this->assertStringContainsString($label, $cells['2026-10-20']['title']);
            $this->assertStringContainsString($note, $cells['2026-10-20']['title'], 'the reason is in the tooltip');
        }
        $this->assertSame([], $by['READY']['cells']);
        $this->assertTrue($by['WRITTEN_OFF']['muted']);
        $this->assertFalse($by['REPAIR']['muted']);

        $html = $this->board()->html();
        foreach ($states as $key => [, $word]) {
            $this->assertStringContainsString('data-state="'.$key.'"', $html);
            $this->assertStringContainsString($word, $html);
        }
        $this->assertSame(1, substr_count($html, 'data-unit-status="written_off"'), 'the written-off column is still in the header');
        $this->assertStringContainsString('occ-muted', $html);
    }

    public function test_a_state_is_painted_from_the_day_of_the_event_that_brought_the_unit_there(): void
    {
        $tent = $this->product();
        $unit = $this->unit($tent, 'T-1', FleetUnitStatus::Repair);
        FleetUnitEvent::create(['fleet_unit_id' => $unit->id, 'actor_id' => null, 'location_id' => $this->location->id, 'type' => FleetUnitEventType::Inspected, 'occurred_at' => '2026-10-10 12:00:00', 'from_status' => FleetUnitStatus::Ready, 'to_status' => FleetUnitStatus::Repair, 'note' => 'стійка зламана']);
        $b = $this->booking($tent, '2026-10-12', '2026-10-13', 1);
        $this->issue($b, $unit);

        $cells = $this->model('2026-10', $tent)['columns'][0]['cells'];
        $this->assertArrayNotHasKey('2026-10-09', $cells);
        $this->assertSame('state', $cells['2026-10-10']['kind']);
        $this->assertStringContainsString('стійка зламана', $cells['2026-10-10']['title']);
        $this->assertSame('booking', $cells['2026-10-12']['kind'], 'a booking wins the day over the state');
        $this->assertStringContainsString('ремонт', $cells['2026-10-12']['title'], 'and the state is still in its tooltip');
        $this->assertSame('state', $cells['2026-10-14']['kind']);
    }

    public function test_the_not_assigned_lane_shows_bookings_that_have_no_unit_yet(): void
    {
        $tent = $this->product();
        $a = $this->unit($tent, 'T-1');
        $this->unit($tent, 'T-2');
        $issued = $this->booking($tent, '2026-10-05', '2026-10-06', 1);
        $this->issue($issued, $a);
        $loose = $this->booking($tent, '2026-10-06', '2026-10-08', 1, BookingStatus::Verbal);
        $pair = $this->booking($tent, '2026-10-06', '2026-10-06', 2);
        $this->issue($pair, $a);

        $model = $this->model('2026-10', $tent);
        $this->assertArrayNotHasKey('2026-10-05', $model['lane'], 'the issued booking stands in its column, not in the lane');
        $this->assertSame(2, $model['lane']['2026-10-06']['count'], 'the loose booking and the one still short of a unit');
        $this->assertSame([$loose->id, $pair->id], $model['lane']['2026-10-06']['booking_ids']);
        $this->assertTrue($model['lane']['2026-10-06']['verbal']);
        $this->assertSame(1, $model['lane']['2026-10-08']['count']);

        $this->board()->assertSeeHtml('data-lane="2"')->assertSeeHtml('data-occ="lane-head"')->assertSee('не призн.');

        $none = $this->product('no-units');
        $this->booking($none, '2026-10-02', '2026-10-02', 3);
        $this->assertSame(3, $this->model('2026-10', $none)['lane']['2026-10-02']['count'], 'a model with no units is only its lane');
    }

    public function test_an_overbooked_day_is_visible_and_names_its_bookings(): void
    {
        $tent = $this->product();
        $this->unit($tent, 'T-1');
        $a = $this->booking($tent, '2026-10-05', '2026-10-06', 1);
        $b = $this->booking($tent, '2026-10-06', '2026-10-08', 1, BookingStatus::Verbal);
        $other = $this->product('other');
        $o = $this->booking($other, '2026-10-06', '2026-10-06', 1);

        $model = $this->model('2026-10', $tent);
        $this->assertTrue($model['lane']['2026-10-06']['over']);
        $this->assertFalse($model['lane']['2026-10-05']['over'], 'one booking of one unit is not over');

        $page = $this->board();
        $page->assertSeeHtml('data-over="1"');
        $page->call('select', $tent->id, '2026-10-06')
            ->assertSeeHtml('data-occ="detail"')
            ->assertSeeHtml('data-booking-card="'.$a->id.'"')
            ->assertSeeHtml('data-booking-card="'.$b->id.'"')
            ->assertDontSeeHtml('data-booking-card="'.$o->id.'"')
            ->assertSeeHtml('data-denominator="1"');
    }

    public function test_the_board_writes_nothing_and_has_no_route_that_does(): void
    {
        $tent = $this->product();
        $a = $this->unit($tent, 'T-1');
        $b = $this->booking($tent, '2026-10-05', '2026-10-06', 2);
        $this->issue($b, $a);
        $this->unit($tent, 'T-2', FleetUnitStatus::Repair);
        $snapshot = fn () => [
            DB::table('rental_bookings')->get()->toJson(),
            DB::table('fleet_units')->get()->toJson(),
            DB::table('fleet_unit_events')->count(),
            DB::table('occupancies')->get()->toJson(),
            DB::table('orders')->get()->toJson(),
        ];
        $before = $snapshot();

        $this->board()->call('select', $tent->id, '2026-10-05')->call('close')->set('busy', true)->set('month', '2026-11');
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
            $this->assertDoesNotMatchRegularExpression('/^(save|create|update|delete|store|assign|cancel|issue|receive)/i', $name);
        }
    }

    public function test_the_board_says_in_words_what_is_not_on_it(): void
    {
        $this->unit($this->product(), 'T-1');
        // P-156: the caveats are folded by default; this test is about their words, so the user unfolds them.
        auth()->user()->forceFill(['board_notes_open' => true])->save();
        $this->board()
            ->assertSee(OccupancyBoard::NOT_SHOWN)
            // P-195: transit is on the board now and the note says so; what is still missing is still said.
            ->assertSee('Дошка показує бронювання, стани одиниць')
            ->assertSee('транзит Новою Поштою туди й назад')
            ->assertSee('без жодного строку')
            ->assertSee('Обслуговування моделей без поштучного обліку')
            ->assertSee('переміщення між пунктами прокату')
            ->assertSee(OccupancyBoard::NOT_SHOWN_HINT)
            ->assertDontSee('таблиця зайнятості містить лише видані одиниці')
            ->assertDontSee('Транзит Новою Поштою (туди й назад), обслуговування поза станами');
    }

    public function test_with_no_unit_at_all_the_board_says_so_instead_of_showing_emptiness(): void
    {
        $tent = $this->product();
        $this->booking($tent, '2026-10-05', '2026-10-05', 2);

        $page = $this->board();
        $page->assertSeeHtml('data-occ="no-units"')->assertSee(OccupancyBoard::NO_UNITS)->assertSee('Одиниць парку ще не заведено');
        $page->assertDontSeeHtml('data-unit-status');
        $page->assertSeeHtml('data-units="" data-mode="tracked" title="Одиниці моделі, крім списаних">Одиниць: невідомо</th>')->assertDontSeeHtml('data-units="0"');
        $this->assertNull($this->model('2026-10', $tent)['units'], 'unknown, never 0');
        $this->assertFalse(app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01'))['has_units']);

        $this->unit($tent, 'T-1');
        $this->board()->assertDontSeeHtml('data-occ="no-units"')->assertSeeHtml('data-unit-status="ready"');
    }

    public function test_only_models_with_a_booking_in_the_month_or_with_units_are_on_the_board(): void
    {
        $inWindow = $this->product('a');
        $withUnit = $this->product('b');
        $this->product('c');
        $old = $this->product('d');
        $this->booking($inWindow, '2026-10-01', '2026-10-02', 1);
        $this->booking($old, '2026-01-01', '2026-01-02', 1);
        $this->unit($withUnit, 'B-1');

        $rows = collect(app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-04'))['groups'])->flatMap(fn ($g) => $g['models']);
        $this->assertEqualsCanonicalizing([$inWindow->id, $withUnit->id], $rows->pluck('product_id')->all());

        $busy = collect(app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-04'), [], true)['groups'])->flatMap(fn ($g) => $g['models']);
        $this->assertSame([$inWindow->id], $busy->pluck('product_id')->all(), 'busy leaves the model with nothing going on this month out');
    }

    public function test_cancelled_does_not_count_and_returned_does(): void
    {
        $tent = $this->product();
        $this->unit($tent, 'T-1');
        $this->booking($tent, '2026-10-05', '2026-10-05', 1, BookingStatus::Cancelled);
        $this->booking($tent, '2026-10-06', '2026-10-06', 1, BookingStatus::Returned);

        $lane = $this->model('2026-10', $tent)['lane'];
        $this->assertArrayNotHasKey('2026-10-05', $lane);
        $this->assertSame(1, $lane['2026-10-06']['count']);
    }

    public function test_the_number_of_queries_does_not_depend_on_days_columns_or_models(): void
    {
        $count = function (callable $run): int {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $run();

            return $n;
        };

        $cat = $this->category('K');
        $one = $this->product('m-0');
        $this->inCategory($one, $cat);
        $this->unit($one, 'M-0');
        $this->booking($one, '2026-02-05', '2026-02-06', 1);
        $small = $count(fn () => app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-02-01')));

        for ($i = 1; $i <= 25; $i++) {
            $p = $this->product("m-{$i}");
            $this->inCategory($p, $cat);
            $u = $this->unit($p, "M-{$i}", $i % 3 === 0 ? FleetUnitStatus::Repair : FleetUnitStatus::Ready);
            $this->unit($p, "N-{$i}");
            $b = $this->booking($p, '2026-10-0'.(1 + $i % 8), '2026-10-1'.($i % 9), 1 + $i % 3);
            $this->issue($b, $u);
        }
        $large = $count(fn () => app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-01')));

        $this->assertSame($small, $large);
        $this->assertSame(9, $large, '8 before P-109, plus the one query that reads the board groups');

        // P-178: the board's marks are read once per request; the test app lives across requests, so the first page would pay the read and the second would not.
        $page = fn (string $month) => $count(function () use ($month) {
            app(BoardMarks::class)->forget();
            $this->board($month);
        });
        $this->assertSame($page('2026-02'), $page('2026-10'), 'the page too: 28 days with one column and 31 days with fifty cost the same');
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

    public function test_a_tracked_model_draws_named_columns_and_a_counted_one_nameless_seats(): void
    {
        $tracked = $this->product('tracked');
        $this->unit($tracked, 'T-1');
        $this->unit($tracked, 'T-2');
        $bag = $this->counted('counted', 3);
        $this->booking($bag, '2026-10-05', '2026-10-07', 2);

        $t = $this->model('2026-10', $tracked);
        $this->assertSame('tracked', $t['mode']);
        $this->assertSame(['T-1', 'T-2'], array_column($t['columns'], 'inventory_no'));
        $this->assertSame([true, true], array_column($t['columns'], 'named'));

        $c = $this->model('2026-10', $bag);
        $this->assertSame('counted', $c['mode']);
        $this->assertSame(3, $c['units']);
        $this->assertSame([false, false, false], array_column($c['columns'], 'named'), 'three seats, none of them a thing with a name');
        $this->assertSame([null, null, null], array_column($c['columns'], 'inventory_no'));
        $this->assertArrayHasKey('2026-10-06', $c['columns'][0]['cells'], 'a booking of 2 fills the first two seats');
        $this->assertArrayHasKey('2026-10-06', $c['columns'][1]['cells']);
        $this->assertSame([], $c['columns'][2]['cells']);
        $this->assertSame([], $c['lane'], 'it fits the capacity, so nothing overflows');

        $this->board()
            ->assertSeeHtml('data-mode="tracked"')->assertSeeHtml('data-mode="counted"')
            ->assertSeeHtml('data-units="3" data-mode="counted" title="Число, введене для моделі без поштучного обліку">Одиниць: 3')
            ->assertSeeHtml('data-occ="seat"')
            ->assertSeeHtml('data-unit-status="ready"');
        $this->assertSame(3, substr_count($this->board()->html(), 'data-occ="seat"'), 'exactly the three seats of the counted model');
    }

    public function test_a_counted_model_with_unknown_capacity_says_unknown_and_has_no_seats(): void
    {
        $bag = $this->counted('unknown', null);
        $this->booking($bag, '2026-10-05', '2026-10-06', 2);

        $model = $this->model('2026-10', $bag);
        $this->assertNull($model['units'], 'unknown, never 0');
        $this->assertSame([], $model['columns']);
        $this->assertSame(2, $model['lane']['2026-10-05']['count']);
        $this->assertFalse($model['lane']['2026-10-05']['over'], 'with no number there is nothing to exceed');

        $this->board()
            ->assertSeeHtml('data-units="" data-mode="counted" title="Число, введене для моделі без поштучного обліку">Одиниць: невідомо')
            ->assertDontSeeHtml('data-units="0"')
            ->assertDontSeeHtml('data-occ="seat"');
    }

    public function test_a_counted_model_with_a_capacity_is_on_the_board_without_a_booking_and_overflow_goes_to_the_lane(): void
    {
        $idle = $this->counted('idle', 2);
        $this->assertSame(2, $this->model('2026-10', $idle)['units']);
        $this->assertCount(2, $this->model('2026-10', $idle)['columns']);

        $this->booking($idle, '2026-10-10', '2026-10-12', 3);
        $model = $this->model('2026-10', $idle);
        $this->assertSame(1, $model['lane']['2026-10-11']['count'], 'two seats taken, the third piece has no seat');
        $this->assertTrue($model['lane']['2026-10-11']['over']);
    }

    /** The declarations of the one rule whose selector is exactly `$selector`, as property => value. */
    private function cssRule(string $selector): array
    {
        $css = file_get_contents(resource_path('css/filament/rental/occupancy-board.css'));
        $css = preg_replace('~/\*.*?\*/~s', '', $css);
        $this->assertGreaterThan(0, preg_match_all('~(?:^|(?<=\}))\s*'.preg_quote($selector, '~').'\s*\{([^}]*)\}~', $css, $found), "the rule `$selector` must exist");

        $rule = [];
        foreach ($found[1] as $body) {
            foreach (array_filter(array_map('trim', explode(';', $body))) as $declaration) {
                [$property, $value] = array_map('trim', explode(':', $declaration, 2));
                $rule[$property] = $value;
            }
        }

        return $rule;
    }

    /** P-140: what a manager gets over HTTP, the header row of the units with its full text. */
    public function test_the_unit_headers_carry_the_whole_inventory_number_and_the_lane_label_over_http(): void
    {
        $longest = 'Skyline 2 Lite №1';
        $tent = $this->product('skyline');
        $this->unit($tent, $longest);
        $this->counted('bag', 2);

        $html = $this->get(OccupancyBoard::getUrl())->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<tr class="occ-h4">(.*?)</tr>~s', $html, $row));
        $cells = [];
        preg_match_all('~<th class="([^"]*)"([^>]*)>(.*?)</th>~s', $row[1], $cells, PREG_SET_ORDER);

        $texts = array_map(fn ($c) => trim(html_entity_decode(strip_tags($c[3]))), $cells);
        sort($texts);
        $this->assertSame(
            collect([$longest, 'не призн.', '·', '·', 'понад'])->sort()->values()->all(),
            $texts,
            'every header in the row holds its whole text, in the markup itself and not only in a title',
        );
        $this->assertStringContainsString('title="'.$longest.'"', $row[1], 'the title stays, as a second signal');
        $this->assertStringContainsString('data-occ="lane-head" title="', $row[1]);
        $this->assertSame(2, substr_count($row[1], 'data-occ="seat" title="'), 'the nameless seats keep their title');
        $this->assertStringNotContainsString('…', $row[1]);
        $this->assertSame(5, substr_count($row[1], '<span class="occ-vt">'), 'every header of the row, seats and lane included, carries the turned text');
    }

    /** P-140: the model name and the "Одиниць: N" rows are exactly what they were. */
    public function test_the_model_name_and_count_rows_are_unchanged(): void
    {
        $tent = $this->product('skyline');
        $this->unit($tent, 'Skyline 2 Lite №1');

        $html = $this->get(OccupancyBoard::getUrl())->assertOk()->getContent();
        $this->assertStringContainsString('<th class="occ-model" colspan="2" title="skyline" data-short="0">skyline</th>', $html);
        $this->assertStringContainsString('<th class="occ-qty" colspan="2" data-units="1" data-mode="tracked" title="Одиниці моделі, крім списаних">Одиниць: 1</th>', $html);

        $this->assertSame('1.75rem', $this->cssRule('.occ-board .occ-h2 th')['top']);
        $this->assertSame('3.5rem', $this->cssRule('.occ-board .occ-h3 th')['top']);
        $this->assertSame('1.75rem', $this->cssRule('.occ-board thead th')['height'], 'the other header rows keep their fixed height');
        $this->assertSame('hidden', $this->cssRule('.occ-board thead th')['overflow']);
    }

    /** P-140: the CSS that turns the row; what it looks like in a browser is not provable here. */
    public function test_the_unit_row_is_vertical_uncut_and_the_column_is_still_3_25rem(): void
    {
        $row = $this->cssRule('.occ-board .occ-h4 th');
        $this->assertSame('vertical-rl', $row['writing-mode'], 'one direction for the whole row');
        $this->assertSame('end', $row['text-align'], 'the turned text sits at the bottom of the cell, where it begins');
        $this->assertArrayNotHasKey('transform', $row, 'the th itself is never turned: its borders and sticky would turn with it');
        $this->assertSame('rotate(180deg)', $this->cssRule('.occ-board .occ-h4 .occ-vt')['transform'], 'the text is turned to read bottom to top');
        $this->assertSame('inline-block', $this->cssRule('.occ-board .occ-h4 .occ-vt')['display'], 'a transform does nothing to an inline box');
        $this->assertSame('visible', $row['overflow'], 'no clipping of the vertical text');
        $this->assertSame('clip', $row['text-overflow'], 'no ellipsis');
        $this->assertSame('auto', $row['height'], 'the row takes the height of its longest header, no number baked in');

        $unit = $this->cssRule('.occ-unit');
        $this->assertSame('3.25rem', $unit['min-width']);
        $this->assertSame('3.25rem', $unit['max-width']);

        $css = file_get_contents(resource_path('css/filament/rental/occupancy-board.css'));
        $this->assertSame(1, substr_count($css, 'writing-mode'), 'the direction is declared once, so no header can turn the other way');
        $this->assertStringNotContainsString('sideways-lr', $css, 'Chrome does not support it');
        $this->assertSame(1, substr_count($css, 'rotate('), 'one turn only: a second would turn the text back');
    }
}
