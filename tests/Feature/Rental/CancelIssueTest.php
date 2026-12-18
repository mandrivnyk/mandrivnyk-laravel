<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\CancelIssue;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Actions\UnpinUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Enums\FleetUnitEventType;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OccupancyCause;
use App\Modules\Rental\Exceptions\IssueCancelRefused;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\FleetUnitEvent;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-232: a mistaken issue is undone, not "returned". The occupancy the issue made is taken away
 * (or, if it only filled a pin, the pin comes back), the booking goes back to the status it was issued
 * from, and the unit's journal says in words that the issue was cancelled.
 */
class CancelIssueTest extends TestCase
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

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->orderId = $this->realOrderId();
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function booking(BookingStatus $status = BookingStatus::Paid): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => $this->tent->id,
            'quantity' => 1, 'date_from' => '2026-10-05', 'date_to' => '2026-10-07',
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

    private function issue(RentalBooking $booking, FleetUnit $unit, bool $pinFirst): void
    {
        if ($pinFirst) {
            app(PinUnit::class)($booking, $unit, $this->manager);
        }
        app(IssueUnit::class)($booking, $unit, $this->manager);
    }

    /** The rows of occupancies for a booking, as plain arrays, for a before/after comparison. */
    private function rows(RentalBooking $booking): array
    {
        return Occupancy::query()->where('booking_id', $booking->id)->orderBy('id')->get()
            ->map(fn (Occupancy $o) => ['id' => $o->id, 'unit' => $o->fleet_unit_id, 'actual_from' => $o->actual_from?->toDateTimeString(), 'actual_to' => $o->actual_to?->toDateTimeString()])->all();
    }

    private function press(RentalBooking $booking, array $data)
    {
        return Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued')
            ->callAction('cancelIssue', $data, ['booking' => $booking->id]);
    }

    private function take(RentalBooking $booking, DepositStatus $status): Deposit
    {
        return Deposit::create(['order_id' => $booking->order_id, 'kind' => DepositKind::Cash, 'status' => $status, 'held_amount' => 1000]);
    }

    public function test_a_pinned_issue_is_cancelled_by_the_screen_and_the_pin_comes_back(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $this->issue($booking, $unit, true);

        $before = $this->rows($booking);
        $this->assertCount(1, $before);
        $this->assertNotNull($before[0]['actual_from'], 'before: issued');

        $this->press($booking, ['unit_id' => $unit->id, 'reason' => 'Натиснули не в тому рядку'])->assertHasNoActionErrors();

        $after = $this->rows($booking);
        $this->assertSame([['id' => $before[0]['id'], 'unit' => $unit->id, 'actual_from' => null, 'actual_to' => null]], $after, 'the pin row is the same row, no longer issued, not closed');
        $this->assertSame(BookingStatus::Paid, $booking->fresh()->status);
        $this->assertSame(FleetUnitStatus::Ready, $unit->fresh()->status);

        $event = FleetUnitEvent::query()->where('type', FleetUnitEventType::IssueCancelled->value)->sole();
        $this->assertSame($unit->id, $event->fleet_unit_id);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame('Видачу скасовано: Натиснули не в тому рядку', $event->note);
        $this->assertSame(0, FleetUnitEvent::query()->where('type', FleetUnitEventType::Returned->value)->count(), 'it is not a return');

        $bookingEvent = RentalBookingEvent::query()->where('booking_id', $booking->id)->orderByDesc('id')->first();
        $this->assertSame([BookingStatus::Issued, BookingStatus::Paid], [$bookingEvent->from_status, $bookingEvent->to_status]);
        $this->assertSame('Видачу скасовано: Натиснули не в тому рядку', $bookingEvent->note);
    }

    public function test_an_issue_with_no_pin_before_it_leaves_no_occupancy_at_all(): void
    {
        $unit = $this->unit('T-2');
        $booking = $this->booking(BookingStatus::Verbal);
        $this->issue($booking, $unit, false);

        $before = $this->rows($booking);
        $this->assertCount(1, $before, 'before: the row made by the issue');

        $this->press($booking, ['unit_id' => $unit->id, 'reason' => 'Не та бронь'])->assertHasNoActionErrors();

        $this->assertSame([], $this->rows($booking), 'after: gone, not closed');
        $this->assertSame(0, Occupancy::query()->whereNotNull('actual_to')->count());
        $this->assertSame(BookingStatus::Verbal, $booking->fresh()->status, 'back to exactly the status it was issued from');
    }

    public function test_an_unpinned_and_repinned_history_is_read_in_order(): void
    {
        $unit = $this->unit('T-3');
        $booking = $this->booking();
        app(PinUnit::class)($booking, $unit, $this->manager);
        app(UnpinUnit::class)($booking, $unit, $this->manager);
        app(IssueUnit::class)($booking, $unit, $this->manager);

        app(CancelIssue::class)($booking, $unit, $this->manager, 'Помилка');

        $this->assertSame([], $this->rows($booking), 'the last pin event was an unpin: the issue made its own row');
    }

    public function test_the_issue_can_be_made_again_after_it_was_cancelled(): void
    {
        $unit = $this->unit('T-4');
        $booking = $this->booking();
        $this->issue($booking, $unit, true);
        app(CancelIssue::class)($booking, $unit, $this->manager, 'Помилка');

        app(IssueUnit::class)($booking, $unit, $this->manager);

        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
        $this->assertCount(1, $this->rows($booking));
        $this->assertNotNull($this->rows($booking)[0]['actual_from']);
    }

    public function test_with_two_units_out_the_booking_stays_issued_until_the_last_is_cancelled(): void
    {
        $a = $this->unit('T-5');
        $b = $this->unit('T-6');
        $booking = $this->booking();
        $this->issue($booking, $a, true);
        $this->issue($booking, $b, false);

        app(CancelIssue::class)($booking, $b, $this->manager, 'Помилка');
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
        $this->assertCount(1, $this->rows($booking));
        $this->assertSame(0, RentalBookingEvent::query()->where('booking_id', $booking->id)->where('note', 'like', 'Видачу скасовано%')->count());

        app(CancelIssue::class)($booking, $a, $this->manager, 'Теж помилка');
        $this->assertSame(BookingStatus::Paid, $booking->fresh()->status);
    }

    public function test_without_a_reason_it_is_not_done(): void
    {
        $unit = $this->unit('T-7');
        $booking = $this->booking();
        $this->issue($booking, $unit, true);
        $before = $this->rows($booking);

        $this->press($booking, ['unit_id' => $unit->id, 'reason' => ''])->assertHasActionErrors(['reason' => 'required']);
        $this->assertSame($before, $this->rows($booking));

        try {
            app(CancelIssue::class)($booking, $unit, $this->manager, "  \n ");
            $this->fail('a blank reason went through');
        } catch (IssueCancelRefused $e) {
            $this->assertSame('Скасування видачі без причини не буває: скажіть словами, що сталося.', $e->getMessage());
        }
        $this->assertSame($before, $this->rows($booking));
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
        $this->assertSame(0, FleetUnitEvent::query()->where('type', FleetUnitEventType::IssueCancelled->value)->count());
    }

    public function test_a_held_deposit_refuses_in_words_and_changes_nothing(): void
    {
        $unit = $this->unit('T-8');
        $booking = $this->booking();
        $this->issue($booking, $unit, true);
        $this->take($booking, DepositStatus::Held);
        $before = $this->rows($booking);

        $this->press($booking, ['unit_id' => $unit->id, 'reason' => 'Помилка']);

        $this->assertNotificationBodyIs('Видачу не скасовано', 'На замовленні є взята застава. Спершу поверніть її на картці замовлення, а потім скасовуйте видачу: інакше застава лишиться за річчю, якої клієнт не отримував.');
        $this->assertSame($before, $this->rows($booking));
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
        $this->assertSame(0, FleetUnitEvent::query()->where('type', FleetUnitEventType::IssueCancelled->value)->count());
    }

    public function test_a_returned_deposit_does_not_stand_in_the_way(): void
    {
        $unit = $this->unit('T-9');
        $booking = $this->booking();
        $this->issue($booking, $unit, true);
        $this->take($booking, DepositStatus::Returned);

        $this->press($booking, ['unit_id' => $unit->id, 'reason' => 'Помилка'])->assertHasNoActionErrors();

        $this->assertSame(BookingStatus::Paid, $booking->fresh()->status);
    }

    public function test_it_is_for_full_access_only(): void
    {
        $booking = $this->booking();
        $staff = User::factory()->staff()->create();

        $this->assertTrue($this->manager->can('cancelIssue', $booking));
        $this->assertFalse($staff->can('cancelIssue', $booking));
    }

    public function test_only_an_issued_unit_of_an_issued_booking_can_be_cancelled(): void
    {
        $unit = $this->unit('T-10');
        $booking = $this->booking();

        $this->expectException(IssueCancelRefused::class);
        app(CancelIssue::class)($booking, $unit, $this->manager, 'Помилка');
    }

    public function test_a_unit_that_is_not_out_under_the_booking_is_refused(): void
    {
        $out = $this->unit('T-11');
        $other = $this->unit('T-12');
        $booking = $this->booking();
        $this->issue($booking, $out, false);

        try {
            app(CancelIssue::class)($booking, $other, $this->manager, 'Помилка');
            $this->fail('a unit that was never issued was cancelled');
        } catch (IssueCancelRefused $e) {
            $this->assertStringContainsString('не видана', $e->getMessage());
        }
        $this->assertCount(1, $this->rows($booking));
    }

    public function test_a_unit_on_a_road_is_refused_and_nothing_is_closed_instead(): void
    {
        $unit = $this->unit('T-13');
        $booking = $this->booking();
        $this->issue($booking, $unit, true);
        Occupancy::create([
            'catalogue_product_id' => $this->tent->id, 'fleet_unit_id' => $unit->id, 'location_id' => $this->location->id,
            'cause' => OccupancyCause::TransitBack, 'booking_id' => $booking->id,
            'planned_from' => '2026-10-05', 'planned_to' => '2026-10-07', 'actual_from' => now(),
        ]);
        $before = $this->rows($booking);

        try {
            app(CancelIssue::class)($booking, $unit, $this->manager, 'Помилка');
            $this->fail('a unit on a road was cancelled');
        } catch (IssueCancelRefused $e) {
            $this->assertStringContainsString('у дорозі', $e->getMessage());
        }
        $this->assertSame($before, $this->rows($booking));
    }

    public function test_an_issue_with_no_trace_in_the_journal_is_refused_rather_than_guessed(): void
    {
        $unit = $this->unit('T-14');
        $booking = $this->booking(BookingStatus::Issued);
        Occupancy::create([
            'catalogue_product_id' => $this->tent->id, 'fleet_unit_id' => $unit->id, 'location_id' => $this->location->id,
            'cause' => OccupancyCause::Booking, 'booking_id' => $booking->id,
            'planned_from' => '2026-10-05', 'planned_to' => '2026-10-07', 'actual_from' => now(),
        ]);
        $before = $this->rows($booking);

        $this->expectException(IssueCancelRefused::class);
        try {
            app(CancelIssue::class)($booking, $unit, $this->manager, 'Помилка');
        } finally {
            $this->assertSame($before, $this->rows($booking));
        }
    }

    public function test_a_real_request_shows_the_way_to_the_action_on_an_issued_booking_only(): void
    {
        $unit = $this->unit('T-15');
        $booking = $this->booking();
        $this->issue($booking, $unit, true);

        $this->get('/admin/booking-issuance?filters[status][value]=issued')->assertOk()
            ->assertSee('Помилкова видача? Натисніть, щоб скасувати')
            ->assertSee("mountAction('cancelIssue', { booking: {$booking->id} })", false);

        app(CancelIssue::class)($booking, $unit, $this->manager, 'Помилка');
        $this->get('/admin/booking-issuance?filters[status][value]=paid')->assertOk()
            ->assertDontSee('Помилкова видача?');
    }

    public function test_the_second_cancellation_of_the_same_issue_is_refused(): void
    {
        $unit = $this->unit('T-16');
        $booking = $this->booking();
        $this->issue($booking, $unit, true);
        app(CancelIssue::class)($booking, $unit, $this->manager, 'Помилка');

        $this->expectException(IssueCancelRefused::class);
        app(CancelIssue::class)($booking, $unit, $this->manager, 'Ще раз');
    }

    public function test_the_page_action_cannot_be_mounted_for_a_booking_that_is_not_issued(): void
    {
        $unit = $this->unit('T-17');
        $booking = $this->booking();
        app(PinUnit::class)($booking, $unit, $this->manager);

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid')
            ->mountAction('cancelIssue', ['booking' => $booking->id])
            ->assertActionNotMounted('cancelIssue');

        $this->assertSame(0, FleetUnitEvent::query()->where('type', FleetUnitEventType::IssueCancelled->value)->count());
    }
}
