<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Actions\AnswerReplacement;
use App\Modules\Rental\Actions\CancelBooking;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\OfferReplacement;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Actions\RefundBooking;
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OfferAnswer;
use App\Modules\Rental\Exceptions\BookingNotCancellable;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Exceptions\RefundRefused;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalBookingRefund;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use LogicException;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-183: the kind of a cancellation, the offer of other gear, and the refund as a FACT with a person.
 *
 * There are no payments in the system and none are added: the refund is a row (who, when, how much,
 * which booking) and an event of the order, never a posting. Money is never returned by a rule; a
 * person names the amount.
 */
class ForceMajeureTest extends TestCase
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
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-fm', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function booking(BookingStatus $status = BookingStatus::Paid): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => $this->tent->id,
            'quantity' => 1, 'date_from' => '2026-10-05', 'date_to' => '2026-10-07',
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1500,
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

    private function cancel(RentalBooking $booking, CancellationKind $kind): void
    {
        app(CancelBooking::class)($booking, $this->manager, $kind, 'Причина словами');
    }

    // ---- the kind -------------------------------------------------------------------------

    public function test_the_cancellation_keeps_its_kind_and_the_reason_beside_it(): void
    {
        $a = $this->booking();
        $b = $this->booking();
        $this->cancel($a, CancellationKind::Client);
        $this->cancel($b, CancellationKind::ForceMajeure);

        $this->assertSame('client', DB::table('rental_bookings')->where('id', $a->id)->value('cancellation_kind'));
        $this->assertSame('force_majeure', DB::table('rental_bookings')->where('id', $b->id)->value('cancellation_kind'));
        $this->assertSame('Причина словами', DB::table('rental_booking_events')->where('booking_id', $b->id)->value('note'));
    }

    public function test_a_second_cancellation_does_not_rewrite_the_kind(): void
    {
        $booking = $this->booking();
        $this->cancel($booking, CancellationKind::Client);
        $this->cancel($booking, CancellationKind::ForceMajeure);

        $this->assertSame(CancellationKind::Client, $booking->fresh()->cancellation_kind);
    }

    public function test_the_kind_is_a_short_column_and_not_a_database_enum(): void
    {
        $column = collect(Schema::getColumns('rental_bookings'))->firstWhere('name', 'cancellation_kind');
        $this->assertStringStartsWith('varchar(16)', $column['type']);
        $this->assertTrue($column['nullable']);
        foreach (CancellationKind::cases() as $kind) {
            $this->assertLessThanOrEqual(16, strlen($kind->value));
        }
    }

    // ---- the money rule depends on the kind: both sides -----------------------------------

    public function test_a_refund_is_recorded_after_force_majeure_with_the_amount_the_time_and_the_person(): void
    {
        $booking = $this->booking();
        $this->cancel($booking, CancellationKind::ForceMajeure);
        $this->travelTo('2026-10-09 12:30:00');

        $refund = app(RefundBooking::class)($booking, $this->manager, 1200, 'Готівкою в магазині');

        $row = DB::table('rental_booking_refunds')->sole();
        $this->assertSame($booking->id, $row->booking_id);
        $this->assertSame('1200.00', $row->amount, 'the manager named the amount; the booking total is 1500 and was not used');
        $this->assertSame('2026-10-09 12:30:00', $row->refunded_at);
        $this->assertSame($this->manager->id, $row->refunded_by);
        $this->assertSame('Готівкою в магазині', $row->note);
        $this->assertSame($refund->id, $row->id);

        $event = DB::table('order_events')->where('type', 'money_refunded')->sole();
        $this->assertSame($this->orderId, $event->order_id);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertStringContainsString('1 200 грн', $event->note);
    }

    public function test_a_refund_after_a_client_cancellation_is_refused_and_writes_nothing(): void
    {
        $booking = $this->booking();
        $this->cancel($booking, CancellationKind::Client);

        try {
            app(RefundBooking::class)($booking, $this->manager, 1500);
            $this->fail('money was returned to a client who backed out');
        } catch (RefundRefused $e) {
            $this->assertStringContainsString('client', $e->getMessage());
        }
        $this->assertSame(0, DB::table('rental_booking_refunds')->count());
        $this->assertSame(0, DB::table('order_events')->where('type', 'money_refunded')->count());
    }

    public function test_a_cancellation_of_unknown_kind_gives_no_refund(): void
    {
        $booking = $this->booking(BookingStatus::Cancelled);
        $this->assertNull($booking->fresh()->cancellation_kind);

        $this->expectException(RefundRefused::class);
        app(RefundBooking::class)($booking, $this->manager, 100);
    }

    public function test_a_booking_that_is_not_cancelled_gives_no_refund(): void
    {
        foreach ([BookingStatus::Request, BookingStatus::Paid, BookingStatus::Issued, BookingStatus::Returned] as $status) {
            $booking = $this->booking($status);
            $booking->update(['cancellation_kind' => CancellationKind::ForceMajeure]);
            try {
                app(RefundBooking::class)($booking, $this->manager, 100);
                $this->fail("refunded a booking in {$status->value}");
            } catch (RefundRefused) {
            }
        }
        $this->assertSame(0, DB::table('rental_booking_refunds')->count());
    }

    public function test_the_amount_must_be_named_and_positive(): void
    {
        $booking = $this->booking();
        $this->cancel($booking, CancellationKind::ForceMajeure);
        foreach ([0, -5] as $amount) {
            try {
                app(RefundBooking::class)($booking, $this->manager, $amount);
                $this->fail('a refund of '.$amount);
            } catch (RefundRefused) {
            }
        }
        $this->assertSame(0, DB::table('rental_booking_refunds')->count());
    }

    public function test_cancelling_as_force_majeure_returns_no_money_by_itself(): void
    {
        $this->cancel($this->booking(), CancellationKind::ForceMajeure);

        $this->assertSame(0, DB::table('rental_booking_refunds')->count(), 'a person records a refund; no rule does');
        $this->assertSame(0, DB::table('order_events')->where('type', 'money_refunded')->count());
    }

    public function test_a_refund_row_does_not_save_without_a_person(): void
    {
        $booking = $this->booking();
        $this->expectException(LogicException::class);
        RentalBookingRefund::create(['booking_id' => $booking->id, 'amount' => 1, 'refunded_at' => now(), 'refunded_by' => null]);
    }

    public function test_there_are_no_payments_in_the_schema(): void
    {
        $tables = collect(array_column(Schema::getTables(DB::getDatabaseName()), 'name'));
        $this->assertSame([], $tables->filter(fn ($t) => preg_match('/pay|money|invoice|transaction|ledger|balance/i', $t))->values()->all());
        $this->assertSame(['rental_booking_refunds'], $tables->filter(fn ($t) => preg_match('/refund/i', $t))->values()->all());
        $columns = collect(Schema::getColumnListing('rental_booking_refunds'))->all();
        $this->assertSame(['id', 'booking_id', 'amount', 'refunded_at', 'refunded_by', 'reason', 'note', 'created_at', 'updated_at'], $columns, 'a fact: no balance, no direction, no counterparty account');
    }

    // ---- the offer ------------------------------------------------------------------------

    public function test_an_offer_is_recorded_and_the_booking_is_left_alone(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        app(PinUnit::class)($booking, $unit, $this->manager);
        $before = DB::table('rental_bookings')->where('id', $booking->id)->first();

        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет на 4 особи');

        $this->assertEquals($before, DB::table('rental_bookings')->where('id', $booking->id)->first());
        $this->assertSame(1, DB::table('occupancies')->where('booking_id', $booking->id)->count(), 'the pin is kept');
        $row = DB::table('rental_booking_offers')->sole();
        $this->assertSame('Намет на 4 особи', $row->offered);
        $this->assertSame($this->manager->id, $row->offered_by);
        $this->assertNull($row->answer);
        $this->assertSame($offer->id, $row->id);
        $event = DB::table('order_events')->where('type', 'offer_made')->sole();
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertStringContainsString('Намет на 4 особи', $event->note);
    }

    public function test_an_offer_needs_words_a_live_booking_and_no_unanswered_offer(): void
    {
        $booking = $this->booking();
        try {
            app(OfferReplacement::class)($booking, $this->manager, '   ');
            $this->fail('an empty offer');
        } catch (RefundRefused) {
        }
        foreach ([BookingStatus::Issued, BookingStatus::Returned, BookingStatus::Cancelled] as $status) {
            try {
                app(OfferReplacement::class)($this->booking($status), $this->manager, 'щось');
                $this->fail("offered for {$status->value}");
            } catch (RefundRefused) {
            }
        }
        app(OfferReplacement::class)($booking, $this->manager, 'перша');
        $this->expectException(RefundRefused::class);
        app(OfferReplacement::class)($booking, $this->manager, 'друга');
    }

    public function test_acceptance_is_recorded_and_the_booking_stays_as_it_was(): void
    {
        $booking = $this->booking();
        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет на 4 особи');

        app(AnswerReplacement::class)($offer, OfferAnswer::Accepted, $this->manager);

        $row = DB::table('rental_booking_offers')->sole();
        $this->assertSame('accepted', $row->answer);
        $this->assertNotNull($row->answered_at);
        $this->assertSame($this->manager->id, $row->answered_by);
        $this->assertSame(BookingStatus::Paid, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->cancellation_kind);
        $this->assertSame($this->manager->id, DB::table('order_events')->where('type', 'offer_accepted')->sole()->actor_id);
    }

    public function test_declining_cancels_as_force_majeure_and_that_kind_allows_the_refund(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        app(PinUnit::class)($booking, $unit, $this->manager);
        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет на 4 особи');

        app(AnswerReplacement::class)($offer, OfferAnswer::Declined, $this->manager);

        $fresh = $booking->fresh();
        $this->assertSame(BookingStatus::Cancelled, $fresh->status);
        $this->assertSame(CancellationKind::ForceMajeure, $fresh->cancellation_kind);
        $this->assertSame(0, DB::table('occupancies')->where('booking_id', $booking->id)->count(), 'the unit is free again');
        $this->assertSame('declined', DB::table('rental_booking_offers')->sole()->answer);
        $this->assertSame(0, DB::table('rental_booking_refunds')->count(), 'declining returns nothing by itself');
        $event = DB::table('order_events')->where('type', 'offer_declined')->sole();
        $this->assertSame($this->manager->id, $event->actor_id);

        app(RefundBooking::class)($booking, $this->manager, 1500);
        $this->assertSame(1, DB::table('rental_booking_refunds')->count());
    }

    public function test_an_offer_is_answered_once(): void
    {
        $offer = app(OfferReplacement::class)($this->booking(), $this->manager, 'Намет');
        app(AnswerReplacement::class)($offer, OfferAnswer::Accepted, $this->manager);

        $this->expectException(RefundRefused::class);
        app(AnswerReplacement::class)($offer, OfferAnswer::Declined, $this->manager);
    }

    public function test_a_refusal_to_cancel_leaves_the_answer_unrecorded(): void
    {
        $unit = $this->unit('T-1');
        $booking = $this->booking();
        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет');
        app(IssueUnit::class)($booking, $unit, $this->manager);
        $booking->update(['status' => BookingStatus::Paid]);

        try {
            app(AnswerReplacement::class)($offer, OfferAnswer::Declined, $this->manager);
            $this->fail('declined against a booking whose unit is out');
        } catch (BookingNotCancellable) {
        }
        $this->assertNull(DB::table('rental_booking_offers')->sole()->answer);
        $this->assertSame(0, DB::table('order_events')->where('type', 'offer_declined')->count());
        $this->assertSame(BookingStatus::Paid, $booking->fresh()->status);
    }

    // ---- the deposit ----------------------------------------------------------------------

    public function test_the_ladder_of_cancelling_is_exactly_request_verbal_paid(): void
    {
        $allowed = [];
        foreach (BookingStatus::cases() as $status) {
            $booking = $this->booking($status);
            if ($status === BookingStatus::Cancelled) {
                continue;
            }
            try {
                $this->cancel($booking, CancellationKind::Client);
                $allowed[] = $status->value;
            } catch (BookingNotCancellable) {
            }
        }
        $this->assertSame(['request', 'verbal', 'paid'], $allowed, 'widening this ladder must be a decision: see the deposit tests below');
    }

    /**
     * P-188 (was a BOUNDARY tripwire, P-183): the card assumed a cancelled booking has no deposit "by
     * construction", and the code first disproved it, because TakeDeposit did not look at the booking.
     * Now it does: a deposit is refused until a booking of the order has been issued, and cancelling
     * is refused for an issued booking, so a cancellable booking cannot have a deposit behind it.
     * This states the absence of the capability (P-182 style): both ways to the old state are shut.
     * A rule that opens either step turns this red.
     */
    public function test_a_cancellable_booking_cannot_have_a_deposit_behind_it_by_construction(): void
    {
        $booking = $this->booking();
        $order = Order::findOrFail($this->orderId);

        try {
            app(TakeDeposit::class)($order, DepositKind::Cash, $this->manager, 1000);
            $this->fail('a deposit was taken before the issue');
        } catch (DepositRefused) {
        }
        $this->assertSame(0, DB::table('deposits')->count());

        // the other way round: once it is issued and a deposit is taken, the booking can no longer be cancelled
        app(IssueUnit::class)($booking, $this->unit('T-188'), $this->manager);
        app(TakeDeposit::class)($order, DepositKind::Cash, $this->manager, 1000);
        try {
            $this->cancel($booking->fresh(), CancellationKind::ForceMajeure);
            $this->fail('an issued booking was cancelled');
        } catch (BookingNotCancellable) {
        }
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
        $this->assertSame('held', DB::table('deposits')->where('order_id', $this->orderId)->sole()->status);
    }

    public function test_issuing_takes_no_deposit_so_nothing_here_creates_one(): void
    {
        $booking = $this->booking();
        app(IssueUnit::class)($booking, $this->unit('T-9'), $this->manager);

        $this->assertSame(0, DB::table('deposits')->count());
        $code = preg_replace('#/\*.*?\*/#s', '', file_get_contents(app_path('Modules/Rental/Actions/CancelBooking.php')));
        $this->assertStringNotContainsString('Deposit', $code, 'cancelling touches no deposit');
    }

    // ---- the screen -----------------------------------------------------------------------

    public function test_the_screen_runs_offer_answer_and_refund_and_says_it(): void
    {
        $booking = $this->booking();
        $page = fn () => Livewire::test(ListBookingIssuance::class)->filterTable('status', $booking->fresh()->status->value);

        $page()->assertActionVisible(TestAction::make('offer')->table($booking))
            ->assertActionHidden(TestAction::make('answer')->table($booking))
            ->assertActionHidden(TestAction::make('refund')->table($booking));
        $page()->callAction(TestAction::make('offer')->table($booking), ['offered' => 'Намет на 4 особи'])->assertHasNoActionErrors();

        $page()->assertActionHidden(TestAction::make('offer')->table($booking))
            ->assertActionVisible(TestAction::make('answer')->table($booking));
        $page()->callAction(TestAction::make('answer')->table($booking), ['answer' => 'declined'])->assertHasNoActionErrors();
        $this->assertSame(CancellationKind::ForceMajeure, $booking->fresh()->cancellation_kind);

        $page()->assertActionVisible(TestAction::make('refund')->table($booking));
        $page()->callAction(TestAction::make('refund')->table($booking), ['amount' => 1500])->assertHasNoActionErrors();
        $this->assertSame('1500.00', DB::table('rental_booking_refunds')->sole()->amount);

        $page()->assertSee('Запропоновано: Намет на 4 особи (відмовився). Повернуто: 1 500 грн')->assertSee('Форсмажор: не змогли видати. Клієнт відмовився від заміни');
    }

    public function test_the_refund_button_is_not_there_after_a_client_cancellation(): void
    {
        $booking = $this->booking();
        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid')
            ->callAction(TestAction::make('cancel')->table($booking), ['kind' => 'client', 'reason' => 'Передумав'])->assertHasNoActionErrors();

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'cancelled')
            ->assertActionHidden(TestAction::make('refund')->table($booking))
            ->assertSee('Клієнт відмовився');
    }

    public function test_a_real_request_shows_the_buttons_and_the_order_card_shows_what_happened(): void
    {
        $booking = $this->booking();
        $this->get('/admin/booking-issuance?filters[status][value]=paid')->assertOk()
            ->assertSee('Запропонувати заміну')->assertSee('Скасувати бронь');

        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет на 4 особи');
        app(AnswerReplacement::class)($offer, OfferAnswer::Declined, $this->manager);
        app(RefundBooking::class)($booking, $this->manager, 1500, 'Віддали готівкою');

        $this->get('/admin/booking-issuance?filters[status][value]=cancelled')->assertOk()->assertSee('Гроші повернуто');

        $response = $this->get(OrderResource::getUrl('view', ['record' => $this->orderId]))->assertOk();
        foreach (['Запропоновано заміну', 'Клієнт відмовився від заміни', 'Гроші за бронь повернуто', 'Намет на 4 особи', '1 500 грн', 'Віддали готівкою'] as $text) {
            $response->assertSee($text);
        }
    }

    public function test_the_policy_gives_the_new_acts_to_the_full_access_role_only(): void
    {
        $booking = $this->booking();
        $stranger = User::factory()->staff()->create();
        foreach (['offer', 'refund'] as $ability) {
            $this->assertTrue($this->manager->can($ability, $booking));
            $this->assertFalse($stranger->can($ability, $booking));
        }
    }

    public function test_every_new_order_event_type_refuses_to_be_saved_without_an_actor(): void
    {
        $refused = 0;
        foreach ([OrderEventType::OfferMade, OrderEventType::OfferAccepted, OrderEventType::OfferDeclined, OrderEventType::MoneyRefunded] as $type) {
            try {
                OrderEvent::create(['order_id' => $this->orderId, 'type' => $type, 'actor_id' => null, 'occurred_at' => now()]);
                $this->fail($type->value.' saved without a person');
            } catch (LogicException) {
                $refused++;
            }
        }
        $this->assertSame(4, $refused);
    }
}
