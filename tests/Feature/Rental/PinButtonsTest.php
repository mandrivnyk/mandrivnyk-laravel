<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-121: the pin and unpin of P-118 reachable from the issuance screen, with every refusal said in words.
 */
class PinButtonsTest extends TestCase
{
    use AssertsNotificationBody;
    use CreatesRealOrder;
    use RefreshDatabase;

    private Location $location;

    private int $orderId;

    private User $manager;

    private CatalogueProduct $tent;

    protected function setUp(): void
    {
        parent::setUp();

        // P-673: as a member of staff with no language of his own sees the panel. The labels are
        // `__()` now, and this test builds the screen WITHOUT a request, so no middleware pins the
        // language and `app.locale` - `en`, the state nobody is ever in - would answer instead. Over
        // HTTP the panel pins it itself (SetAdminLocale), and `AdminLocaleTest` holds that `en` is
        // still what an untouched application says, so the pin stays here and not in `Tests\TestCase`.
        app()->setLocale((string) config('locales.default'));

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->orderId = $this->realOrderId();
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function booking(BookingStatus $status = BookingStatus::Paid, ?CatalogueProduct $product = null, string $from = '2026-10-05', string $to = '2026-10-07'): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => ($product ?? $this->tent)->id,
            'quantity' => 1, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function unit(string $no, FleetUnitStatus $status = FleetUnitStatus::Ready): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no,
            'current_location_id' => $this->location->id, 'status' => $status, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function page(string $status = 'paid')
    {
        return Livewire::test(ListBookingIssuance::class)->filterTable('status', $status);
    }

    private function pin(RentalBooking $booking, FleetUnit $unit, string $status = 'paid'): void
    {
        $this->page($status)->callAction(TestAction::make('pin')->table($booking), ['unit_id' => $unit->id])->assertHasNoActionErrors();
    }

    public function test_a_unit_is_pinned_from_the_screen_and_seen_at_once(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();

        $page = $this->page();
        $page->assertSee('нічого не закріплено');
        $page->callAction(TestAction::make('pin')->table($booking), ['unit_id' => $unit->id])->assertHasNoActionErrors();

        $page->assertSee('П T-1')->assertDontSee('нічого не закріплено');
        $this->assertNull(Occupancy::sole()->actual_from);
        $this->assertSame(BookingStatus::Paid, $booking->fresh()->status);
    }

    public function test_the_pin_comes_off_from_the_same_place(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $this->pin($booking, $unit);

        $page = $this->page();
        $page->assertSee('П T-1');
        $page->callAction(TestAction::make('unpin')->table($booking), ['unit_id' => $unit->id])->assertHasNoActionErrors();

        $page->assertDontSee('П T-1')->assertSee('нічого не закріплено');
        $this->assertSame(0, Occupancy::count());
    }

    public function test_pinned_reads_differently_from_issued(): void
    {
        $pinned = $this->unit('T-1');
        $issued = $this->unit('T-2');
        $a = $this->booking();
        $b = $this->booking();
        $this->pin($a, $pinned);
        app(IssueUnit::class)($b, $issued, $this->manager);

        $rows = fn (string $status) => $this->page($status);
        $rows('paid')->assertSee('Закріплено, не видано')->assertSee('П T-1')->assertDontSee('П T-2');
        $rows('issued')->assertSee('T-2')->assertDontSee('П T-2')->assertDontSee('T-1');
    }

    public function test_a_closed_booking_says_there_is_nothing_to_pin_to(): void
    {
        $this->unit('T-1');

        foreach ([BookingStatus::Cancelled, BookingStatus::Returned] as $status) {
            $booking = $this->booking($status);
            $this->page($status->value)
                ->mountAction(TestAction::make('pin')->table($booking))
                ->assertMountedActionModalSee('закріплювати нема за чим')
                ->assertMountedActionModalDontSee('Вільних речей');
        }
        $this->assertSame(0, Occupancy::count());
    }

    public function test_a_closed_booking_refuses_the_call(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking(BookingStatus::Cancelled);

        $this->page('cancelled')->callAction(TestAction::make('pin')->table($booking), ['unit_id' => $unit->id]);

        $this->assertSame(0, Occupancy::count());
        $this->assertSame(0, FleetUnitEvent::count());
    }

    public function test_a_unit_that_is_not_ready_says_it_is_not_ready_and_nobody_knows_when(): void
    {
        $this->unit('T-1');
        $this->unit('T-2', FleetUnitStatus::Cleaning);
        $this->unit('T-3', FleetUnitStatus::Recompleting);
        $this->unit('T-4', FleetUnitStatus::Repair);
        $booking = $this->booking();

        $this->page()->mountAction(TestAction::make('pin')->table($booking))
            ->assertMountedActionModalSee('T-2: поки не готова (чиститься); коли буде готова — невідомо')
            ->assertMountedActionModalSee('T-3: поки не готова (доукомплектовується)')
            ->assertMountedActionModalSee('T-4: поки не готова (у ремонті)')
            ->assertMountedActionModalDontSee('T-1: ');
    }

    public function test_a_unit_that_is_not_ready_cannot_be_chosen(): void
    {
        $this->unit('T-1');
        $dirty = $this->unit('T-2', FleetUnitStatus::Cleaning);
        $booking = $this->booking();

        $this->page()->callAction(TestAction::make('pin')->table($booking), ['unit_id' => $dirty->id])->assertHasActionErrors(['unit_id']);
        $this->assertSame(0, Occupancy::count());
    }

    public function test_a_unit_held_by_another_booking_says_who_holds_it(): void
    {
        $pinnedElsewhere = $this->unit('T-1');
        $issuedElsewhere = $this->unit('T-2');
        $this->unit('T-3');
        $other = $this->booking();
        $third = $this->booking(BookingStatus::Paid);
        $this->pin($other, $pinnedElsewhere);
        app(IssueUnit::class)($third, $issuedElsewhere, $this->manager);
        $mine = $this->booking();

        $this->page()->mountAction(TestAction::make('pin')->table($mine))
            ->assertMountedActionModalSee("T-1: зайнята — закріплена за бронню #{$other->id}")
            ->assertMountedActionModalSee("T-2: зайнята — видана за бронню #{$third->id}")
            ->assertMountedActionModalDontSee('T-3: ');
    }

    public function test_a_unit_pinned_to_this_booking_says_so(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $this->pin($booking, $unit);

        $this->page()->mountAction(TestAction::make('pin')->table($booking))
            ->assertMountedActionModalSee('T-1: зайнята — уже закріплена за цією бронню');
    }

    public function test_an_untracked_model_says_there_are_no_units_to_pin(): void
    {
        $bulk = CatalogueProduct::create(['slug' => 'bulk', 'servicing_days' => 1, 'tracks_units' => false]);
        $booking = $this->booking(BookingStatus::Paid, $bulk);

        $this->page()->mountAction(TestAction::make('pin')->table($booking))
            ->assertMountedActionModalSee('Цю модель не ведуть поштучно');
    }

    public function test_an_issued_unit_is_not_unpinned_and_the_screen_says_why(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        app(IssueUnit::class)($booking, $unit, $this->manager);

        $this->page('issued')->mountAction(TestAction::make('unpin')->table($booking))
            ->assertMountedActionModalSee('T-1: видана, а не закріплена')
            ->assertMountedActionModalSee('поверненням');
        $this->page('issued')->callAction(TestAction::make('unpin')->table($booking), ['unit_id' => $unit->id]);

        $this->assertNotNull(Occupancy::sole()->actual_from, 'the issued row is untouched');
        $this->assertSame(0, FleetUnitEvent::where('type', FleetUnitEventType::Unpinned->value)->count());
    }

    public function test_the_events_carry_the_person_who_pressed(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $other = User::factory()->fullAccess()->create();
        $this->actingAs($other);

        $this->pin($booking, $unit);
        $this->page()->callAction(TestAction::make('unpin')->table($booking), ['unit_id' => $unit->id]);

        $events = FleetUnitEvent::orderBy('id')->get();
        $this->assertSame([FleetUnitEventType::Pinned, FleetUnitEventType::Unpinned], $events->pluck('type')->all());
        $this->assertSame([$other->id, $other->id], $events->pluck('actor_id')->all());
        $this->assertNotSame($this->manager->id, $other->id);
    }

    public function test_with_the_role_the_buttons_are_there_and_without_it_nothing_answers(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $this->pin($booking, $unit);

        $this->page()->assertActionVisible(TestAction::make('pin')->table($booking))
            ->assertActionVisible(TestAction::make('unpin')->table($booking));

        foreach ([User::factory()->staff()->create(), User::factory()->staff()->create(['role' => 'catalogue_only'])] as $user) {
            $this->actingAs($user);
            $this->assertFalse($user->can('pin', $booking));
            $this->assertFalse($user->can('unpin', $booking));
            Livewire::test(ListBookingIssuance::class)->assertForbidden();
        }
        $this->assertSame(1, Occupancy::count(), 'the pin is still there');
        $this->assertSame(1, FleetUnitEvent::count());
    }

    public function test_the_screen_costs_the_same_queries_with_pins_on_it(): void
    {
        $units = collect(range(1, 6))->map(fn ($i) => $this->unit("T-$i"));
        $count = function (int $rows) use ($units): int {
            DB::table('occupancies')->delete();
            DB::table('rental_bookings')->delete();
            for ($i = 0; $i < $rows; $i++) {
                $b = $this->booking();
                $this->pin($b, $units[$i]);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid')->assertSee('П T-1');
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->assertSame($count(1), $count(6), 'the number of queries does not grow with the bookings on the screen');
    }

    /** P-211: a call that reaches the action for a closed booking is told why, in the same words as the modal. */
    public function test_a_call_for_a_closed_booking_tells_the_person_there_is_nothing_to_pin_to(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking(BookingStatus::Cancelled);

        $this->page('cancelled')->callAction(TestAction::make('pin')->table($booking), ['unit_id' => $unit->id]);

        $this->assertNotificationBody('Не закріплено', 'закріплювати нема за чим');
    }
}
