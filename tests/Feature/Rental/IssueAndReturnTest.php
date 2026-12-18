<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\InspectUnit;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Exceptions\UnitNotIssuable;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Filament\Resources\FleetUnits\RelationManagers\EventsRelationManager;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-103: issue, receive, inspect. Three acts of a person, each an event of the unit.
 */
class IssueAndReturnTest extends TestCase
{
    /**
     * P-166: the day this file runs on. An open occupancy (issued, not inspected)
     * whose planned end is before today is held for every later period too
     * (UnitAvailability, ADR 0011), so the answer to "is the unit free on the 9th"
     * depends on the clock. The bookings here end on 2026-10-08, the last day on
     * which they are not yet overdue; the clock stands there for the whole file.
     */
    private const TODAY = '2026-10-08';

    use CreatesRealOrder;
    use RefreshDatabase;

    private Location $location;

    private int $orderId;

    private User $manager;

    private CatalogueProduct $tent;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->travelTo(self::TODAY);
        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->orderId = $this->realOrderId();
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function booking(string $from = '2026-10-05', string $to = '2026-10-07', BookingStatus $status = BookingStatus::Paid, ?CatalogueProduct $product = null): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => ($product ?? $this->tent)->id,
            'quantity' => 1, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function unit(string $no, FleetUnitStatus $status = FleetUnitStatus::Ready, ?CatalogueProduct $product = null): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => ($product ?? $this->tent)->id, 'inventory_no' => $no,
            'current_location_id' => $this->location->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function issue(RentalBooking $booking, FleetUnit $unit, ?string $reason = null): FleetUnitEvent
    {
        return app(IssueUnit::class)($booking, $unit, $this->manager, $reason);
    }

    private function freeNos(string $from, string $to): array
    {
        return app(UnitAvailability::class)->freeFor($this->tent->id, CarbonImmutable::parse($from), CarbonImmutable::parse($to))->pluck('inventory_no')->all();
    }

    private function snapshot(): array
    {
        return [
            DB::table('fleet_units')->get()->toJson(),
            DB::table('fleet_unit_events')->count(),
            DB::table('occupancies')->get()->toJson(),
            DB::table('rental_bookings')->get()->toJson(),
            DB::table('rental_booking_events')->count(),
        ];
    }

    public function test_issue_assigns_the_unit_and_writes_an_event_with_the_actor(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();

        $event = $this->issue($booking, $unit);

        $this->assertSame(FleetUnitEventType::Issued, $event->type);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame($unit->id, $event->fleet_unit_id);
        $this->assertSame(FleetUnitStatus::Ready, $event->from_status);
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);

        $occupancy = Occupancy::sole();
        $this->assertSame($unit->id, $occupancy->fleet_unit_id);
        $this->assertSame($booking->id, $occupancy->booking_id);
        $this->assertNotNull($occupancy->actual_from);
        $this->assertNull($occupancy->actual_to);

        $bookingEvent = RentalBookingEvent::sole();
        $this->assertSame($this->manager->id, $bookingEvent->actor_id);
        $this->assertSame(BookingStatus::Paid, $bookingEvent->from_status);
        $this->assertSame(BookingStatus::Issued, $bookingEvent->to_status);
    }

    public function test_only_ready_and_not_taken_units_are_offered(): void
    {
        $this->unit('T-1');
        $this->unit('T-2', FleetUnitStatus::Cleaning);
        $this->unit('T-3', FleetUnitStatus::Recompleting);
        $this->unit('T-4', FleetUnitStatus::Repair);
        $this->unit('T-5', FleetUnitStatus::WrittenOff);
        $this->unit('T-6');
        $other = CatalogueProduct::create(['slug' => 'other', 'servicing_days' => 1, 'tracks_units' => true]);
        $this->unit('X-1', FleetUnitStatus::Ready, $other);
        $this->issue($this->booking('2026-10-06', '2026-10-06'), FleetUnit::where('inventory_no', 'T-6')->first());

        $this->assertSame(['T-1', 'T-6'], $this->freeNos('2026-10-01', '2026-10-02'), 'the other dates: T-6 is free');
        $this->assertSame(['T-1'], $this->freeNos('2026-10-05', '2026-10-07'), 'only ready, same model, not taken on these dates');
    }

    public function test_a_unit_issued_under_one_booking_is_not_offered_to_another_on_the_same_dates(): void
    {
        $unit = $this->unit('T-1');
        $this->unit('T-2');
        $this->issue($this->booking('2026-10-05', '2026-10-08'), $unit);

        $this->assertSame(['T-2'], $this->freeNos('2026-10-07', '2026-10-09'), 'overlap on the 7th and 8th');
        $this->assertSame(['T-2'], $this->freeNos('2026-10-08', '2026-10-08'), 'the last day is inclusive');
        $this->assertSame(['T-1', 'T-2'], $this->freeNos('2026-10-09', '2026-10-10'), 'a day after is free');
        $this->assertSame(['T-1', 'T-2'], $this->freeNos('2026-10-01', '2026-10-04'));
    }

    public function test_a_unit_not_returned_after_its_booking_ended_stays_held_for_every_later_period(): void
    {
        $this->unit('T-1');
        $this->unit('T-2');
        $this->issue($this->booking('2026-10-05', '2026-10-08'), FleetUnit::where('inventory_no', 'T-1')->first());

        $this->assertSame(['T-1', 'T-2'], $this->freeNos('2026-10-09', '2026-10-10'), 'on the last day the booking is not overdue yet');

        $this->travelTo('2026-10-09');
        $this->assertSame(['T-2'], $this->freeNos('2026-10-09', '2026-10-10'), 'P-166: overdue and not returned, the unit is held on later dates too');
        $this->assertSame(['T-2'], $this->freeNos('2026-11-20', '2026-11-21'), 'held until it is returned and inspected, not until today');
    }

    public function test_return_makes_the_booking_returned_and_the_unit_stays_held(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking('2026-10-05', '2026-10-07');
        $this->issue($booking, $unit);

        $events = app(ReceiveBooking::class)($booking, $this->manager);

        $this->assertSame(BookingStatus::Returned, $booking->fresh()->status);
        $this->assertCount(1, $events);
        $this->assertSame(FleetUnitEventType::Returned, $events[0]->type);
        $this->assertSame($this->manager->id, $events[0]->actor_id);
        $this->assertSame(FleetUnitStatus::Ready, $unit->fresh()->status, 'return does not touch the status');
        $this->assertNull(Occupancy::sole()->actual_to, 'the occupancy is still open');
        $this->assertSame([], $this->freeNos('2026-10-05', '2026-10-07'), 'returned but not inspected: not offered');
        $this->travelTo('2026-10-15');
        $this->assertSame([], $this->freeNos('2026-10-20', '2026-10-21'), 'the dates passed: still held until inspected');
        $this->travelTo(self::TODAY);
        $this->assertTrue(app(UnitAvailability::class)->isOut($unit));

        app(ReceiveBooking::class)($booking, $this->manager);
        $this->assertSame(1, FleetUnitEvent::where('type', 'returned')->count(), 'a second return writes nothing');
    }

    public static function inspectionResults(): array
    {
        return [
            'ready' => [FleetUnitStatus::Ready, true],
            'cleaning' => [FleetUnitStatus::Cleaning, false],
            'recompleting' => [FleetUnitStatus::Recompleting, false],
            'repair' => [FleetUnitStatus::Repair, false],
            'written_off' => [FleetUnitStatus::WrittenOff, false],
        ];
    }

    /** @dataProvider inspectionResults */
    #[DataProvider('inspectionResults')]
    public function test_inspection_sets_one_of_five_statuses_and_only_ready_returns_the_unit_to_circulation(FleetUnitStatus $result, bool $back): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking('2026-10-05', '2026-10-07');
        $this->issue($booking, $unit);
        app(ReceiveBooking::class)($booking, $this->manager);

        $event = app(InspectUnit::class)($unit, $result, $this->manager, 'looked');

        $this->assertSame(FleetUnitEventType::Inspected, $event->type);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame(FleetUnitStatus::Ready, $event->from_status);
        $this->assertSame($result, $event->to_status);
        $this->assertSame($result, $unit->fresh()->status);
        $this->assertNotNull(Occupancy::query()->where('cause', 'booking')->sole()->actual_to, 'the inspection frees the hold');
        // P-195: a status that needs servicing also opens a servicing row, and only that one.
        $this->assertSame(in_array($result, [FleetUnitStatus::Cleaning, FleetUnitStatus::Recompleting, FleetUnitStatus::Repair], true) ? 1 : 0, Occupancy::query()->where('cause', 'servicing')->whereNull('actual_to')->count());
        $this->assertSame($back ? ['T-1'] : [], $this->freeNos('2026-10-05', '2026-10-07'));
        $this->travelTo('2026-10-15');
        $this->assertSame($back ? ['T-1'] : [], $this->freeNos('2026-10-20', '2026-10-21'));
        $this->travelTo(self::TODAY);
    }

    public function test_inspection_does_not_close_the_hold_of_a_booking_that_is_still_issued(): void
    {
        $unit = $this->unit('T-1');
        $this->issue($this->booking(), $unit);

        app(InspectUnit::class)($unit, FleetUnitStatus::Ready, $this->manager);

        $this->assertNull(Occupancy::sole()->actual_to);
        $this->assertSame([], $this->freeNos('2026-10-05', '2026-10-07'));
    }

    public function test_a_unit_that_is_not_ready_is_refused_unless_the_manager_insists_with_a_reason(): void
    {
        $dirty = $this->unit('T-1', FleetUnitStatus::Cleaning);
        $booking = $this->booking();

        try {
            $this->issue($booking, $dirty);
            $this->fail('expected a refusal');
        } catch (UnitNotIssuable) {
        }
        foreach (['', '   '] as $blank) {
            try {
                $this->issue($booking, $dirty, $blank);
                $this->fail('a blank reason is not a reason');
            } catch (UnitNotIssuable) {
            }
        }
        $this->assertSame(0, Occupancy::count());
        $this->assertSame(0, FleetUnitEvent::count());
        $this->assertSame(BookingStatus::Paid, $booking->fresh()->status);

        $event = $this->issue($booking, $dirty, 'client agreed to take it wet');

        $this->assertSame('Наполягання: client agreed to take it wet', $event->note);
        $this->assertSame(FleetUnitStatus::Cleaning, $event->from_status);
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
    }

    public function test_a_unit_that_is_still_out_cannot_be_issued_a_second_time_without_insisting(): void
    {
        $unit = $this->unit('T-1');
        $this->issue($this->booking('2026-10-05', '2026-10-06'), $unit);

        $this->expectException(UnitNotIssuable::class);
        $this->issue($this->booking('2026-10-20', '2026-10-21'), $unit);
    }

    public function test_a_unit_of_another_model_is_not_issued(): void
    {
        $other = CatalogueProduct::create(['slug' => 'other', 'servicing_days' => 1, 'tracks_units' => true]);
        $this->expectException(\InvalidArgumentException::class);
        $this->issue($this->booking(), $this->unit('X-1', FleetUnitStatus::Ready, $other));
    }

    public function test_nothing_is_written_without_a_person_acting(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $this->issue($booking, $unit);
        $before = $this->snapshot();

        $this->travel(30)->days();
        $this->artisan('schedule:run')->assertSuccessful();
        $this->get(OccupancyBoard::getUrl())->assertOk();
        Livewire::test(ListBookingIssuance::class)->assertOk();
        Livewire::test(ListFleetUnits::class)->assertOk();
        app(UnitAvailability::class)->freeFor($this->tent->id, now(), now());

        $this->assertSame($before, $this->snapshot(), 'a month later, with every screen opened, nothing moved');
        $this->assertNotContains(null, FleetUnitEvent::pluck('actor_id')->all(), 'every event carries a person');
    }

    public function test_the_board_names_the_assigned_unit(): void
    {
        $unit = $this->unit('T-77');
        $this->unit('T-2');
        $booking = $this->booking('2026-10-05', '2026-10-06');
        $this->booking('2026-10-06', '2026-10-06');
        $this->issue($booking, $unit);

        $grid = app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-04'));
        $model = collect($grid['groups'])->flatMap(fn ($g) => $g['models'])->firstWhere('product_id', $this->tent->id);
        $columns = collect($model['columns'])->keyBy('inventory_no');
        $this->assertArrayNotHasKey('2026-10-04', $columns['T-77']['cells']);
        $this->assertSame($booking->id, $columns['T-77']['cells']['2026-10-05']['booking_id']);
        $this->assertSame($booking->id, $columns['T-77']['cells']['2026-10-06']['booking_id']);
        $this->assertSame([], $columns['T-2']['cells'], 'the other unit has nothing issued');
        $this->assertSame(1, $model['lane']['2026-10-06']['count'], 'the booking nobody issued is in the lane');
        $this->assertArrayNotHasKey('2026-10-05', $model['lane']);

        Livewire::test(OccupancyBoard::class)->set('month', '2026-10')
            ->assertSeeHtml('data-booking="'.$booking->id.'"')
            ->call('select', $this->tent->id, '2026-10-06')
            ->assertSeeHtml('<dd data-occ="detail-units">T-77</dd>')
            ->assertSeeHtml('<dd data-occ="detail-units">ще не видано</dd>');
    }

    public function test_the_board_costs_the_same_nine_queries_with_units_assigned(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $p = CatalogueProduct::create(['slug' => "m-{$i}", 'servicing_days' => 1, 'tracks_units' => true]);
            $u = $this->unit("U-{$i}", FleetUnitStatus::Ready, $p);
            $this->issue($this->booking('2026-10-05', '2026-10-06', BookingStatus::Paid, $p), $u);
        }
        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });
        app(OccupancyGrid::class)->build(CarbonImmutable::parse('2026-10-04'));

        $this->assertSame(9, $n, 'eight before P-109, plus the one query that reads the board groups');
    }

    public function test_an_empty_fleet_says_there_is_nothing_to_issue(): void
    {
        $booking = $this->booking();

        $this->assertSame([], $this->freeNos('2026-10-05', '2026-10-07'));
        $this->assertStringContainsString('ще немає', BookingIssuanceResource::freeUnitsText($booking, 0, 0));
        $this->assertStringContainsString('наполягши', BookingIssuanceResource::freeUnitsText($booking, 0, 2));
        $this->assertStringContainsString('1 з 2', BookingIssuanceResource::freeUnitsText($booking, 1, 2));

        Livewire::test(ListBookingIssuance::class)
            ->filterTable('status', 'paid')
            ->callAction(TestAction::make('issue')->table($booking), [])
            ->assertHasActionErrors(['unit_id' => 'required']);
        $this->assertSame(0, Occupancy::count(), 'with no units nothing can be issued, and nothing breaks');
    }

    public function test_the_screen_issues_receives_and_inspects_and_the_journal_shows_it(): void
    {
        $unit = $this->unit('T-1');
        $this->unit('T-2', FleetUnitStatus::Repair);
        $booking = $this->booking();

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid')
            ->callAction(TestAction::make('issue')->table($booking), ['unit_id' => $unit->id])
            ->assertHasNoActionErrors();
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued')
            ->assertSee('T-1')
            ->callAction(TestAction::make('receive')->table($booking));
        $this->assertSame(BookingStatus::Returned, $booking->fresh()->status);

        Livewire::test(ListFleetUnits::class)
            ->callAction(TestAction::make('inspect')->table($unit), ['result' => 'cleaning', 'note' => 'mud'])
            ->assertHasNoActionErrors();
        $this->assertSame(FleetUnitStatus::Cleaning, $unit->fresh()->status);

        Livewire::test(EventsRelationManager::class, ['ownerRecord' => $unit, 'pageClass' => EditFleetUnit::class])
            ->assertCanSeeTableRecords($unit->events)
            ->assertSee($this->manager->name)
            ->assertSee('mud');
        $this->assertSame(['issued', 'returned', 'inspected'], $unit->events()->orderBy('id')->get()->map(fn ($e) => $e->type->value)->all());
    }

    public function test_insisting_through_the_screen_needs_the_tick_and_a_reason(): void
    {
        $this->unit('T-1');
        $dirty = $this->unit('T-2', FleetUnitStatus::Cleaning);
        $booking = $this->booking();
        $page = fn () => Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid');

        $page()->callAction(TestAction::make('issue')->table($booking), ['insist' => true, 'insist_unit_id' => $dirty->id])
            ->assertHasActionErrors(['reason' => 'required']);
        $page()->callAction(TestAction::make('issue')->table($booking), ['unit_id' => $dirty->id])
            ->assertHasActionErrors();
        $this->assertSame(0, Occupancy::count());

        $page()->callAction(TestAction::make('issue')->table($booking), ['insist' => true, 'insist_unit_id' => $dirty->id, 'reason' => 'urgent'])
            ->assertHasNoActionErrors();
        $this->assertSame('Наполягання: urgent', FleetUnitEvent::sole()->note);
    }

    public function test_without_the_role_there_is_no_access(): void
    {
        foreach ([User::factory()->staff()->create(), User::factory()->staff()->create(['role' => 'catalogue_only'])] as $user) {
            $this->actingAs($user);
            $this->assertFalse(BookingIssuanceResource::canAccess());
            $this->assertFalse($user->can('issue', new RentalBooking));
            $this->assertFalse($user->can('receive', new RentalBooking));
            $this->assertFalse($user->can('inspect', new FleetUnit));
        }
        $this->assertTrue(FleetUnitResource::canAccess() === false);
    }
}
