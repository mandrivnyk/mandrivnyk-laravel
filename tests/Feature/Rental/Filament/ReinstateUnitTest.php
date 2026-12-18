<?php

namespace Tests\Feature\Rental\Filament;

use App\Models\User;
use App\Modules\Rental\Actions\InspectUnit;
use App\Modules\Rental\Actions\ReinstateUnit;
use App\Modules\Rental\Actions\TransitionUnit;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Exceptions\UnitNotWrittenOff;
use App\Modules\Rental\Exceptions\UnitWrittenOff;
use App\Modules\Rental\Filament\Resources\FleetUnits\FleetUnitResource;
use App\Modules\Rental\Filament\Resources\FleetUnits\Pages\ListFleetUnits;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-190: a written-off unit comes back into the park by an action with a required reason.
 */
class ReinstateUnitTest extends TestCase
{
    use RefreshDatabase;

    private Location $location;

    private User $manager;

    private CatalogueProduct $tent;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $this->tent->id, 'locale' => 'ru', 'name' => 'Палатка Омега']);
    }

    private function unit(string $no = 'T-1', FleetUnitStatus $status = FleetUnitStatus::WrittenOff): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no,
            'current_location_id' => $this->location->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function row(FleetUnit $unit): TestAction
    {
        return TestAction::make('reinstate')->table($unit);
    }

    public function test_a_written_off_unit_is_reinstated_with_a_reason_into_recompleting_and_the_event_has_the_actor(): void
    {
        $unit = $this->unit();

        Livewire::test(ListFleetUnits::class)
            ->callAction($this->row($unit), ['reason' => 'знайшлася в підвалі'])
            ->assertHasNoActionErrors();

        $this->assertSame(FleetUnitStatus::Recompleting, $unit->refresh()->status);
        $event = FleetUnitEvent::sole();
        $this->assertSame(FleetUnitEventType::Reinstated, $event->type);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame(FleetUnitStatus::WrittenOff, $event->from_status);
        $this->assertSame(FleetUnitStatus::Recompleting, $event->to_status);
        $this->assertSame('знайшлася в підвалі', $event->note);
        $this->assertNotNull($event->occurred_at);
    }

    public function test_without_a_reason_nothing_happens(): void
    {
        $unit = $this->unit();

        foreach ([null, '', '   '] as $reason) {
            Livewire::test(ListFleetUnits::class)
                ->callAction($this->row($unit), ['reason' => $reason])
                ->assertHasActionErrors(['reason']);
        }

        $this->assertSame(FleetUnitStatus::WrittenOff, $unit->refresh()->status);
        $this->assertSame(0, FleetUnitEvent::count());
    }

    public function test_the_server_side_refuses_a_blank_reason_too(): void
    {
        $unit = $this->unit();

        $this->expectException(InvalidArgumentException::class);
        try {
            app(ReinstateUnit::class)($unit, $this->manager, '  ');
        } finally {
            $this->assertSame(FleetUnitStatus::WrittenOff, $unit->fresh()->status);
            $this->assertSame(0, FleetUnitEvent::count());
        }
    }

    public function test_the_park_number_grows_by_one(): void
    {
        $this->unit('T-1', FleetUnitStatus::Ready);
        $unit = $this->unit('T-2');

        $this->assertStringContainsString('Палатка Омега — в парку 1 од.', Livewire::test(ListFleetUnits::class)->html());

        app(ReinstateUnit::class)($unit, $this->manager, 'помилка');

        $this->assertStringContainsString('Палатка Омега — в парку 2 од.', Livewire::test(ListFleetUnits::class)->html());
    }

    public function test_a_reinstated_unit_can_be_written_off_again_and_inspected_back_to_ready(): void
    {
        $unit = $this->unit();
        app(ReinstateUnit::class)($unit, $this->manager, 'помилка');

        app(InspectUnit::class)($unit, FleetUnitStatus::Ready, $this->manager);
        $this->assertSame(FleetUnitStatus::Ready, $unit->fresh()->status);

        Livewire::test(ListFleetUnits::class)->callAction(TestAction::make('writeOff')->table($unit))->assertHasNoActionErrors();
        $this->assertSame(FleetUnitStatus::WrittenOff, $unit->fresh()->status);

        app(ReinstateUnit::class)($unit, $this->manager, 'знову помилка');
        $this->assertSame(FleetUnitStatus::Recompleting, $unit->fresh()->status);
    }

    public function test_the_actions_hidden_for_a_written_off_unit_stay_hidden_and_reinstate_shows_only_there(): void
    {
        $off = $this->unit('T-1');
        $ready = $this->unit('T-2', FleetUnitStatus::Ready);

        Livewire::test(ListFleetUnits::class)
            ->assertActionHidden(TestAction::make('writeOff')->table($off))
            ->assertActionHidden(TestAction::make('inspect')->table($off))
            ->assertActionVisible($this->row($off))
            ->assertActionVisible(TestAction::make('writeOff')->table($ready))
            ->assertActionVisible(TestAction::make('inspect')->table($ready))
            ->assertActionHidden($this->row($ready));
    }

    public function test_the_real_page_offers_the_button_on_a_written_off_row(): void
    {
        $this->unit();

        $html = $this->get(FleetUnitResource::getUrl('index'))->assertOk()->getContent();

        $this->assertStringContainsString('Повернути в парк', $html);

    }

    public function test_the_write_off_modal_text_points_at_the_way_back(): void
    {
        $text = (string) FleetUnitResource::writeOffAction()->getModalDescription();

        $this->assertStringContainsString('Повернути в парк', $text);
        $this->assertStringNotContainsString('не можна', $text);
    }

    public function test_without_full_access_the_action_is_not_run(): void
    {
        $unit = $this->unit();
        $this->actingAs(User::factory()->staff()->create());

        try {
            Livewire::test(ListFleetUnits::class)->callAction($this->row($unit), ['reason' => 'x']);
        } catch (\Throwable) {
        }

        $this->assertSame(FleetUnitStatus::WrittenOff, $unit->fresh()->status);
        $this->assertSame(0, FleetUnitEvent::count());
        $this->assertFalse(FleetUnitResource::reinstateAction()->record($unit)->isAuthorized(), 'the action itself carries the permission');

        $this->actingAs($this->manager);
        $this->assertTrue(FleetUnitResource::reinstateAction()->record($unit)->isAuthorized());
    }

    public function test_only_a_written_off_unit_is_reinstated_and_the_other_doors_stay_shut(): void
    {
        $ready = $this->unit('T-1', FleetUnitStatus::Ready);
        $off = $this->unit('T-2');

        try {
            app(ReinstateUnit::class)($ready, $this->manager, 'x');
            $this->fail('a ready unit was reinstated');
        } catch (UnitNotWrittenOff) {
        }

        foreach ([
            fn () => app(TransitionUnit::class)($off, FleetUnitStatus::Ready, $this->manager),
            fn () => app(InspectUnit::class)($off, FleetUnitStatus::Ready, $this->manager),
            fn () => app(TransitionUnit::class)->record($off, FleetUnitStatus::Ready, $this->manager, FleetUnitEventType::Inspected),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} left the write-off");
            } catch (UnitWrittenOff) {
            }
        }

        // Even the reinstatement door does not lead back into the write-off, or from a live unit.
        foreach ([[$off, FleetUnitStatus::WrittenOff], [$ready, FleetUnitStatus::Cleaning]] as [$unit, $to]) {
            try {
                app(TransitionUnit::class)->record($unit, $to, $this->manager, FleetUnitEventType::Reinstated, 'x');
                $this->fail('the reinstatement door was misused');
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertSame(0, FleetUnitEvent::count());
        $this->assertSame(FleetUnitStatus::WrittenOff, $off->fresh()->status);
        $this->assertSame(FleetUnitStatus::Ready, $ready->fresh()->status);
    }
}
