<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\InspectUnit;
use App\Modules\Rental\Actions\TransitionUnit;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Exceptions\UnitWrittenOff;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\EditFleetUnit;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * M-13 / ADR 0013: a unit's status changes only through TransitionUnit, which writes the event with
 * the actor and the status together. The tests look at the trace (the event), not only the result.
 */
class UnitStatusEventTest extends TestCase
{
    use RefreshDatabase;

    private Location $location;

    private User $manager;

    private CatalogueProduct $tent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function unit(string $no = 'T-1', FleetUnitStatus $status = FleetUnitStatus::Ready): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no, 'size' => null,
            'current_location_id' => $this->location->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    public static function states(): array
    {
        return [
            'ready' => [FleetUnitStatus::Ready, FleetUnitStatus::Repair],
            'cleaning' => [FleetUnitStatus::Cleaning, FleetUnitStatus::Ready],
            'recompleting' => [FleetUnitStatus::Recompleting, FleetUnitStatus::Ready],
            'repair' => [FleetUnitStatus::Repair, FleetUnitStatus::Ready],
            'written_off' => [FleetUnitStatus::WrittenOff, FleetUnitStatus::Ready],
        ];
    }

    #[DataProvider('states')]
    public function test_a_change_into_each_of_the_five_statuses_writes_an_event_with_the_actor(FleetUnitStatus $to, FleetUnitStatus $from): void
    {
        $unit = $this->unit('T-1', $from);

        $event = app(TransitionUnit::class)($unit, $to, $this->manager, 'why');

        $this->assertSame(FleetUnitEventType::StatusChanged, $event->type);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame($from, $event->from_status);
        $this->assertSame($to, $event->to_status);
        $this->assertSame('why', $event->note);
        $this->assertNotNull($event->occurred_at);
        $this->assertSame($to, $unit->status, 'the caller model is in sync');
        $this->assertSame($to->value, DB::table('fleet_units')->where('id', $unit->id)->value('status'));
        $this->assertSame(1, FleetUnitEvent::where('fleet_unit_id', $unit->id)->count());
    }

    public function test_the_write_off_from_the_screen_leaves_a_trace_with_the_actor(): void
    {
        $a = $this->unit('T-1');
        $b = $this->unit('T-2');

        Livewire::test(ListFleetUnits::class)
            ->callAction(TestAction::make('writeOff')->table($a))
            ->assertHasNoActionErrors();
        Livewire::test(EditFleetUnit::class, ['record' => $b->getKey()])
            ->callAction('writeOff')
            ->assertHasNoActionErrors();

        foreach ([$a, $b] as $unit) {
            $event = FleetUnitEvent::where('fleet_unit_id', $unit->id)->sole();
            $this->assertSame(FleetUnitEventType::StatusChanged, $event->type);
            $this->assertSame($this->manager->id, $event->actor_id, 'the write-off names the person');
            $this->assertSame(FleetUnitStatus::Ready, $event->from_status);
            $this->assertSame(FleetUnitStatus::WrittenOff, $event->to_status);
            $this->assertSame(FleetUnitStatus::WrittenOff, $unit->fresh()->status);
        }
    }

    public function test_the_inspection_goes_through_the_same_path(): void
    {
        $unit = $this->unit();

        $event = app(InspectUnit::class)($unit, FleetUnitStatus::Repair, $this->manager, 'bent pole');

        $this->assertSame(FleetUnitEventType::Inspected, $event->type);
        $this->assertSame(FleetUnitStatus::Repair, $unit->fresh()->status);

        $changes = 0;
        FleetUnit::updating(function (FleetUnit $u) use (&$changes) {
            if ($u->isDirty('status')) {
                $changes++;
                $this->assertTrue(TransitionUnit::isOpenFor($u), 'the window is open: the write comes from TransitionUnit');
            }
        });
        app(InspectUnit::class)($unit, FleetUnitStatus::Ready, $this->manager);
        $this->assertSame(1, $changes);
    }

    public function test_status_cannot_be_changed_any_other_way(): void
    {
        $unit = $this->unit();

        foreach ([
            fn () => $unit->update(['status' => FleetUnitStatus::WrittenOff]),
            function () use ($unit) {
                $unit->status = FleetUnitStatus::Repair;
                $unit->save();
            },
            fn () => $unit->forceFill(['status' => FleetUnitStatus::Cleaning])->save(),
            fn () => FleetUnit::find($unit->id)->update(['status' => 'written_off']),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} changed the status");
            } catch (LogicException) {
            }
            $unit->refresh();
            $this->assertSame(FleetUnitStatus::Ready, $unit->status);
        }

        $this->assertSame('ready', DB::table('fleet_units')->where('id', $unit->id)->value('status'));
        $this->assertSame(0, FleetUnitEvent::count());
    }

    public function test_the_window_is_closed_after_the_operation_and_for_other_units(): void
    {
        $a = $this->unit('T-1');
        $b = $this->unit('T-2');

        FleetUnit::updating(function (FleetUnit $u) use ($a, $b) {
            if ($u->is($a)) {
                $this->assertTrue(TransitionUnit::isOpenFor($a));
                $this->assertFalse(TransitionUnit::isOpenFor($b));
            }
        });
        app(TransitionUnit::class)($a, FleetUnitStatus::Repair, $this->manager);

        $this->assertFalse(TransitionUnit::isOpenFor($a), 'closed once the write is done');
        $this->expectException(LogicException::class);
        $b->update(['status' => FleetUnitStatus::Repair]);
    }

    public function test_other_fields_still_save_normally(): void
    {
        $unit = $this->unit();

        $unit->update(['condition_note' => 'patched', 'size' => 'L']);

        $this->assertSame('patched', $unit->fresh()->condition_note);
        $this->assertSame(0, FleetUnitEvent::count());
    }

    public function test_a_failed_event_write_leaves_the_status_alone(): void
    {
        $unit = $this->unit();
        FleetUnitEvent::creating(fn () => throw new \RuntimeException('event write failed'));

        try {
            app(TransitionUnit::class)($unit, FleetUnitStatus::Repair, $this->manager);
            $this->fail('the event write was made to fail');
        } catch (\RuntimeException) {
        }

        $this->assertSame('ready', DB::table('fleet_units')->where('id', $unit->id)->value('status'));
    }

    public function test_a_failed_status_write_removes_the_event(): void
    {
        $unit = $this->unit();
        FleetUnit::updating(fn () => throw new \RuntimeException('status write failed'));

        try {
            app(TransitionUnit::class)($unit, FleetUnitStatus::Repair, $this->manager);
            $this->fail('the status write was made to fail');
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, FleetUnitEvent::count(), 'the event is rolled back with the status');
        $this->assertSame('ready', DB::table('fleet_units')->where('id', $unit->id)->value('status'));
    }

    public function test_an_event_without_a_stored_actor_is_impossible(): void
    {
        $unit = $this->unit();

        foreach ([
            fn () => app(TransitionUnit::class)($unit, FleetUnitStatus::Repair, new User),
            fn () => app(TransitionUnit::class)($unit, FleetUnitStatus::Repair, null),
            fn () => app(InspectUnit::class)($unit, FleetUnitStatus::Repair, new User),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} went through without an actor");
            } catch (InvalidArgumentException|\TypeError) {
            }
        }

        $this->assertSame(0, FleetUnitEvent::count());
        $this->assertSame(FleetUnitStatus::Ready, $unit->fresh()->status);
    }

    public function test_a_change_into_the_same_status_writes_nothing(): void
    {
        $unit = $this->unit();

        $this->assertNull(app(TransitionUnit::class)($unit, FleetUnitStatus::Ready, $this->manager));

        $this->assertSame(0, FleetUnitEvent::count());
    }

    public function test_a_written_off_unit_is_refused_by_the_server_for_every_path(): void
    {
        $unit = $this->unit('T-1', FleetUnitStatus::WrittenOff);

        foreach ([
            fn () => app(InspectUnit::class)($unit, FleetUnitStatus::Ready, $this->manager),
            fn () => app(InspectUnit::class)($unit, FleetUnitStatus::WrittenOff, $this->manager),
            fn () => app(TransitionUnit::class)($unit, FleetUnitStatus::Ready, $this->manager),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} touched a written-off unit");
            } catch (UnitWrittenOff) {
            }
        }

        $this->assertSame(0, FleetUnitEvent::count());
        $this->assertSame(FleetUnitStatus::WrittenOff, $unit->fresh()->status);
    }

    public function test_a_forged_inspect_request_on_a_written_off_unit_changes_nothing(): void
    {
        $unit = $this->unit('T-1', FleetUnitStatus::WrittenOff);

        // Filament refuses to run an action that is hidden, so the forged call dies before our code.
        // The refusal of InspectUnit itself is proved above, with no screen in between.
        $page = Livewire::test(ListFleetUnits::class);
        try {
            $page->callAction(TestAction::make('inspect')->table($unit), ['result' => 'ready']);
        } catch (\Throwable) {
        }

        $this->assertSame(FleetUnitStatus::WrittenOff, $unit->fresh()->status);
        $this->assertSame(0, FleetUnitEvent::count());
    }
}
