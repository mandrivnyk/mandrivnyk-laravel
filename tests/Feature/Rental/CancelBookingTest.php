<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\CancelBooking;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Availability\BookingConflicts;
use App\Modules\Rental\Availability\OccupancyGrid;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Exceptions\BookingNotCancellable;
use App\Modules\Rental\Exceptions\UnitNotPinnable;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Fleet\PinReasons;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-169: the only code that sets `cancelled`, and what the five readers of that status see afterwards.
 *
 * After issue nothing is cancelled: the thing is out and comes back by a return (ADR 0010, "фізична
 * зайнятість"). Before issue (request, verbal, paid) it may be, with a reason, and it frees the unit.
 */
class CancelBookingTest extends TestCase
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

        // P-680: the words come from `__()` now, and a test that builds the panel or calls the class
        // directly never passes `SetAdminLocale`, so `app.locale` - `en` - would answer. Over HTTP the
        // panel pins the user's language, defaulting to `locales.default` (P-671/P-672); same pin here.
        app()->setLocale((string) config('locales.default'));

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->orderId = $this->realOrderId();
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function booking(BookingStatus $status = BookingStatus::Paid, string $from = '2026-10-05', string $to = '2026-10-07'): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => $this->tent->id,
            'quantity' => 1, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function unit(string $no): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function cancel(RentalBooking $booking, string $reason = 'Клієнт відмовився'): mixed
    {
        return app(CancelBooking::class)($booking, $this->manager, CancellationKind::Client, $reason);
    }

    private function freeIds(string $from = '2026-10-05', string $to = '2026-10-07'): array
    {
        return app(UnitAvailability::class)->freeFor($this->tent->id, CarbonImmutable::parse($from), CarbonImmutable::parse($to))->pluck('id')->all();
    }

    public function test_cancelling_sets_the_status_and_keeps_the_row(): void
    {
        foreach ([BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid] as $from) {
            $booking = $this->booking($from);
            $this->cancel($booking);
            $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->status, $from->value);
        }
        $this->assertSame(3, RentalBooking::count(), 'a cancelled booking stays in the history');
    }

    public function test_the_pinned_unit_is_offered_again_on_the_same_dates(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        app(PinUnit::class)($booking, $unit, $this->manager);
        $this->assertSame([], $this->freeIds(), 'held while the booking lives');

        $this->cancel($booking);

        $this->assertSame([$unit->id], $this->freeIds());
        $this->assertSame(0, Occupancy::count());
        $other = $this->booking(BookingStatus::Paid);
        $this->assertNotNull(app(PinUnit::class)($other, $unit, $this->manager), 'and it can be pinned to another booking');
    }

    public function test_each_released_unit_gets_an_unpinned_event_with_the_actor(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        app(PinUnit::class)($booking, $unit, $this->manager);
        $canceller = User::factory()->fullAccess()->create();

        app(CancelBooking::class)($booking, $canceller, CancellationKind::Client, 'Передумав');

        $event = $unit->events()->where('type', FleetUnitEventType::Unpinned->value)->sole();
        $this->assertSame($canceller->id, $event->actor_id);
        $this->assertSame("Booking #{$booking->id} cancelled", $event->note);
    }

    public function test_the_booking_event_names_who_when_from_to_and_why(): void
    {
        $booking = $this->booking(BookingStatus::Verbal);
        $canceller = User::factory()->fullAccess()->create();
        $this->travelTo('2026-10-09 12:00:00');

        app(CancelBooking::class)($booking, $canceller, CancellationKind::Client, '  Клієнт відмовився  ');

        $event = $booking->events()->sole();
        $this->assertSame($canceller->id, $event->actor_id);
        $this->assertSame(BookingStatus::Verbal, $event->from_status);
        $this->assertSame(BookingStatus::Cancelled, $event->to_status);
        $this->assertSame('2026-10-09 12:00:00', $event->occurred_at->format('Y-m-d H:i:s'));
        $this->assertSame('Клієнт відмовився', $event->note, 'the reason is kept, trimmed');
        $this->assertSame($this->location->id, $event->location_id);
    }

    public function test_a_reason_is_required_and_bounded(): void
    {
        $booking = $this->booking();
        foreach (['', '   '] as $reason) {
            try {
                $this->cancel($booking, $reason);
                $this->fail('an empty reason must be refused');
            } catch (BookingNotCancellable) {
            }
        }
        try {
            $this->cancel($booking, str_repeat('я', 256));
            $this->fail('a reason over the column must be refused');
        } catch (BookingNotCancellable) {
        }
        $this->assertSame(BookingStatus::Paid, $booking->fresh()->status);
        $this->assertSame(0, $booking->events()->count());
    }

    public function test_after_issue_nothing_is_cancelled(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        app(IssueUnit::class)($booking, $unit, $this->manager);

        try {
            $this->cancel($booking);
            $this->fail('an issued booking must not be cancelled');
        } catch (BookingNotCancellable) {
        }
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
        $this->assertSame(1, Occupancy::whereNull('actual_to')->whereNotNull('actual_from')->count(), 'the issued unit stays out');

        app(ReceiveBooking::class)($booking, $this->manager);
        $this->expectException(BookingNotCancellable::class);
        $this->cancel($booking);
    }

    public function test_the_status_alone_refuses_issued_and_returned_even_with_no_occupancy_left(): void
    {
        foreach ([BookingStatus::Issued, BookingStatus::Returned] as $status) {
            $booking = $this->booking($status);
            try {
                $this->cancel($booking);
                $this->fail("{$status->value} must not be cancelled");
            } catch (BookingNotCancellable) {
            }
            $this->assertSame($status, $booking->fresh()->status);
        }
    }

    public function test_a_booking_with_an_issued_unit_is_refused_whatever_its_status_says(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        app(IssueUnit::class)($booking, $unit, $this->manager);
        $booking->update(['status' => BookingStatus::Paid]);

        $this->expectException(BookingNotCancellable::class);
        $this->cancel($booking);
    }

    public function test_cancelling_twice_writes_nothing_the_second_time(): void
    {
        $booking = $this->booking();
        $this->assertNotNull($this->cancel($booking));
        $this->assertNull($this->cancel($booking, 'ще раз'));
        $this->assertSame(1, $booking->events()->count());
    }

    public function test_the_order_and_its_status_are_not_touched(): void
    {
        $booking = $this->booking();
        $before = DB::table('orders')->where('id', $this->orderId)->first();

        $this->cancel($booking);

        $this->assertEquals($before, DB::table('orders')->where('id', $this->orderId)->first());
    }

    public function test_reader_booking_conflicts_ignores_a_cancelled_booking(): void
    {
        $booking = $this->booking();
        $find = fn () => app(BookingConflicts::class)->find($this->tent->id, CarbonImmutable::parse('2026-10-05'), CarbonImmutable::parse('2026-10-07'))->pluck('id')->all();
        $this->assertSame([$booking->id], $find());

        $this->cancel($booking);

        $this->assertSame([], $find());
    }

    public function test_readers_occupancy_grid_cells_and_detail_ignore_a_cancelled_booking(): void
    {
        $this->unit('T-1');
        $booking = $this->booking();
        $grid = app(OccupancyGrid::class);
        $month = CarbonImmutable::parse('2026-10-01');
        $lane = fn () => collect($grid->build($month)['groups'])->flatMap(fn ($g) => $g['models'])->firstWhere('product_id', $this->tent->id)['lane'];

        $this->assertArrayHasKey('2026-10-06', $lane());
        $this->assertSame(1, $grid->bookingsOn($this->tent->id, CarbonImmutable::parse('2026-10-06'))->count());

        $this->cancel($booking);

        $this->assertArrayNotHasKey('2026-10-06', $lane());
        $this->assertSame(0, $grid->bookingsOn($this->tent->id, CarbonImmutable::parse('2026-10-06'))->count());
    }

    public function test_readers_pin_unit_and_pin_reasons_refuse_a_cancelled_booking(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $this->cancel($booking);

        try {
            app(PinUnit::class)($booking, $unit, $this->manager);
            $this->fail('a cancelled booking takes no pin');
        } catch (UnitNotPinnable $e) {
            $this->assertStringContainsString('cancelled', $e->getMessage());
        }
        $this->assertStringContainsString('закріплювати нема за чим', app(PinReasons::class)->whyBookingTakesNone($booking->fresh()));
        $this->assertSame(0, Occupancy::count());
    }

    public function test_the_screen_cancels_with_a_reason_and_shows_it(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        app(PinUnit::class)($booking, $unit, $this->manager);

        $page = Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid');
        $page->callAction(TestAction::make('cancel')->table($booking), ['kind' => 'client', 'reason' => ''])->assertHasActionErrors(['reason' => 'required']);
        $this->assertSame(BookingStatus::Paid, $booking->fresh()->status);

        $page = Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid');
        $page->callAction(TestAction::make('cancel')->table($booking), ['kind' => 'client', 'reason' => 'Поїздка скасована'])->assertHasNoActionErrors();

        $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->status);
        $this->assertSame([$unit->id], $this->freeIds());
        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'cancelled')->assertSee('Поїздка скасована');
    }

    public function test_the_button_is_there_before_issue_and_gone_after(): void
    {
        foreach ([BookingStatus::Request, BookingStatus::Verbal, BookingStatus::Paid] as $status) {
            $booking = $this->booking($status);
            Livewire::test(ListBookingIssuance::class)->filterTable('status', $status->value)
                ->assertActionVisible(TestAction::make('cancel')->table($booking));
        }
        foreach ([BookingStatus::Issued, BookingStatus::Returned, BookingStatus::Cancelled] as $status) {
            $booking = $this->booking($status);
            Livewire::test(ListBookingIssuance::class)->filterTable('status', $status->value)
                ->assertActionHidden(TestAction::make('cancel')->table($booking));
        }
    }

    public function test_a_real_request_renders_the_button_and_a_non_manager_cannot_cancel(): void
    {
        $this->booking();
        $this->get('/admin/booking-issuance?filters[status][value]=paid')->assertOk()->assertSee('Скасувати бронь');

        $stranger = User::factory()->staff()->create();
        $this->assertFalse($stranger->can('cancel', RentalBooking::first()));
        $this->assertTrue($this->manager->can('cancel', RentalBooking::first()));
    }

    /**
     * P-683: the refusal was English in every language. The message stays the Ukrainian one (the log and the tests read
     * it); the panel says it through `translated()`, here in German and English on the real action.
     */
    public function test_a_refusal_is_said_in_the_language_of_the_panel(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        app(IssueUnit::class)($booking, $unit, $this->manager);
        $booking->update(['status' => BookingStatus::Paid]);

        $this->assertSame('Бронь у статусі «issued» не скасовується: видана повертається поверненням, а повернена вже історія.', BookingNotCancellable::notWithdrawable('issued')->getMessage());
        $this->assertSame('Скасування потребує причини словами.', BookingNotCancellable::reasonMissing()->getMessage());

        foreach (['de' => ['Nicht storniert', 'wird nicht storniert'], 'en' => ['Not cancelled', 'is not cancelled']] as $locale => [$title, $words]) {
            app()->setLocale($locale);
            $this->assertDoesNotMatchRegularExpression('/\p{Cyrillic}/u', BookingNotCancellable::notWithdrawable('issued')->translated(), $locale);
            $this->assertDoesNotMatchRegularExpression('/\p{Cyrillic}/u', BookingNotCancellable::reasonMissing()->translated(), $locale);
            $this->assertDoesNotMatchRegularExpression('/\p{Cyrillic}/u', BookingNotCancellable::reasonTooLong(255)->translated(), $locale);
            Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid')
                ->callAction(TestAction::make('cancel')->table($booking), ['kind' => CancellationKind::Client->value, 'reason' => 'x']);
            $this->assertNotificationBody($title, $words, 'issued');
        }
    }
}
