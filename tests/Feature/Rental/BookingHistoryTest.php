<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\CancelBooking;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Labels\BookingHistory;
use App\Modules\Rental\Labels\BookingStatusLabel;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-235: the events of a booking, already written, are seen from the issuance screen: who, when, from which state
 * to which, the note. The words are pinned on the mounted modal (`Livewire::test()->assertMountedActionModalSee`): Filament mounts
 * the modal by a Livewire request, so a plain HTTP response cannot carry them (the same limit as P-234). The plain
 * request proves the way to it: the cell with the number of the booking.
 */
class BookingHistoryTest extends TestCase
{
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
        $this->manager = User::factory()->fullAccess()->create(['name' => 'Олена Менеджерка']);
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function booking(BookingStatus $status = BookingStatus::Paid, ?int $legacyId = null): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => $this->tent->id,
            'quantity' => 1, 'date_from' => '2026-10-05', 'date_to' => '2026-10-07',
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => $status, 'channel' => 'site', 'legacy_id' => $legacyId,
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function event(RentalBooking $b, ?BookingStatus $from, BookingStatus $to, ?User $actor, string $at, ?string $note = null): RentalBookingEvent
    {
        return RentalBookingEvent::create([
            'booking_id' => $b->id, 'actor_id' => $actor?->id, 'location_id' => $this->location->id,
            'from_status' => $from, 'to_status' => $to, 'occurred_at' => $at, 'note' => $note,
        ]);
    }

    private function history(RentalBooking $b, string $status = 'paid')
    {
        return Livewire::test(ListBookingIssuance::class)->filterTable('status', $status)->mountAction('history', ['booking' => $b->id]);
    }

    public function test_the_history_says_who_when_which_states_and_the_note(): void
    {
        $b = $this->booking();
        $this->event($b, BookingStatus::Issued, BookingStatus::Returned, $this->manager, '2026-10-07 18:40:00', 'Повернули з браком');
        $this->event($b, BookingStatus::Paid, BookingStatus::Issued, $this->manager, '2026-10-05 10:15:00');

        $h = $this->history($b, 'paid')->assertActionMounted('history');

        $h->assertMountedActionModalSee('Що сталося з бронню '.$b->id);
        $h->assertMountedActionModalSee('05.10.2026 13:15 · Олена Менеджерка · '.BookingStatusLabel::label(BookingStatus::Paid).' → '.BookingStatusLabel::label(BookingStatus::Issued));
        $h->assertMountedActionModalSee('07.10.2026 21:40 · Олена Менеджерка · '.BookingStatusLabel::label(BookingStatus::Issued).' → '.BookingStatusLabel::label(BookingStatus::Returned).' · Повернули з браком');
        $h->assertSeeInOrder(['05.10.2026 13:15', '07.10.2026 21:40']);
    }

    public function test_the_states_are_words_never_codes(): void
    {
        $b = $this->booking();
        $this->event($b, BookingStatus::Paid, BookingStatus::Issued, $this->manager, '2026-10-05 10:15:00');

        $h = $this->history($b);

        $h->assertMountedActionModalDontSee('paid → issued');
        $h->assertMountedActionModalDontSee(['paid →', '→ issued']);
        $h->assertMountedActionModalSee(BookingStatusLabel::label(BookingStatus::Paid));
    }

    public function test_a_real_cancellation_by_the_action_is_seen_with_its_reason_and_person(): void
    {
        $b = $this->booking();
        app(CancelBooking::class)($b, $this->manager, CancellationKind::Client, 'Передумав їхати');

        $h = $this->history($b, 'cancelled');

        $h->assertMountedActionModalSee('Олена Менеджерка · '.BookingStatusLabel::label(BookingStatus::Paid).' → '.BookingStatusLabel::label(BookingStatus::Cancelled).' · Передумав їхати');
    }

    public function test_an_event_without_a_person_and_a_same_state_event_read_without_empty_cells(): void
    {
        $b = $this->booking(BookingStatus::Issued);
        $this->event($b, null, BookingStatus::Request, null, '2026-10-01 09:00:00');
        $this->event($b, BookingStatus::Issued, BookingStatus::Issued, $this->manager, '2026-10-06 12:00:00', 'Продовжено до 09.10.2026 (було 07.10.2026): дощ');

        $h = $this->history($b, 'issued');

        $h->assertMountedActionModalSee('01.10.2026 12:00 · '.BookingHistory::NO_ACTOR.' · — → '.BookingStatusLabel::label(BookingStatus::Request));
        $h->assertMountedActionModalSee(BookingHistory::SAME_STATE.BookingStatusLabel::label(BookingStatus::Issued).' · Продовжено до 09.10.2026');
    }

    public function test_a_migrated_booking_without_events_says_the_journal_was_not_kept_and_that_it_is_not_nothing(): void
    {
        $b = $this->booking(BookingStatus::Returned, 4321);

        $h = $this->history($b, 'returned');

        $h->assertMountedActionModalSee('перенесена зі старого сайту');
        $h->assertMountedActionModalSee('Це не означає, що з нею нічого не сталося');
        $h->assertMountedActionModalDontSee(BookingHistory::EMPTY_OWN);
    }

    public function test_an_own_booking_without_events_says_nothing_was_written_yet(): void
    {
        $b = $this->booking();

        $h = $this->history($b);

        $h->assertMountedActionModalSee(BookingHistory::EMPTY_OWN);
        $h->assertMountedActionModalDontSee('перенесена');
    }

    public function test_the_modal_says_where_the_offers_and_the_refunds_are(): void
    {
        $this->history($this->booking())->assertMountedActionModalSee('журналі замовлення');
    }

    public function test_a_real_request_shows_the_way_to_the_history_on_every_row(): void
    {
        $b = $this->booking();

        $this->get('/admin/booking-issuance?filters[status][value]=paid')->assertOk()
            ->assertSee("mountAction('history', { booking: {$b->id} })", false)
            ->assertSee('Що з нею було? Натисніть, щоб побачити історію');
    }

    public function test_without_the_role_the_history_is_not_mounted(): void
    {
        $b = $this->booking();
        $this->event($b, null, BookingStatus::Paid, $this->manager, '2026-10-01 09:00:00');
        $this->actingAs(User::factory()->create());

        $this->assertFalse(auth()->user()->can('view', $b));
        Livewire::test(ListBookingIssuance::class)->assertForbidden();
    }

    public function test_the_list_does_not_read_events_and_costs_the_same_queries_with_history(): void
    {
        $count = function (int $rows): int {
            DB::table('rental_booking_events')->delete();
            DB::table('rental_bookings')->delete();
            for ($i = 0; $i < $rows; $i++) {
                $b = $this->booking();
                $this->event($b, BookingStatus::Request, BookingStatus::Paid, $this->manager, '2026-10-01 09:00:00', 'Оплата');
                $this->event($b, BookingStatus::Paid, BookingStatus::Issued, $this->manager, '2026-10-02 09:00:00');
            }
            Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid');
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid');
            $log = DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertEmpty(array_filter($log, fn ($q) => preg_match('/from `rental_booking_events` where/', $q['query'])), 'the list reads no events by row');

            return count($log);
        };

        $this->assertSame($count(1), $count(6), 'the number of queries does not grow with the bookings on the screen');
    }
}
