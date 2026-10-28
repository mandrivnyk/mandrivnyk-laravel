<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Rental\Actions\AnswerReplacement;
use App\Modules\Rental\Actions\CancelBooking;
use App\Modules\Rental\Actions\ExtendBooking;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\OfferReplacement;
use App\Modules\Rental\Actions\RefundBooking;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OfferAnswer;
use App\Modules\Rental\Exceptions\RefundRefused;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * P-196: a replacement (and an extension) leaves a row in the journal of sums, and a refund is allowed
 * for a booking that is not cancelled when a replacement made it cheaper; the ceiling is read from the
 * journal. 3 days of the old tent cost 1250.60 (four digits stored), of the mat 200, of the big tent 2100.
 */
class RefundAfterReplacementTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Location $location;

    private CatalogueProduct $tent;

    private CatalogueProduct $mat;

    private CatalogueProduct $big;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2030-02-06 10:00:00');
        $this->location = Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create(['name' => 'Олена']);
        $this->actingAs($this->manager);
        $this->tent = $this->product('tent', 'Намет 2', [1 => 500.40, 2 => 900.60, 3 => 1250.60, 4 => 1500, 5 => 1700]);
        $this->mat = $this->product('mat', 'Килимок', [1 => 100, 2 => 150, 3 => 200, 4 => 250, 5 => 300]);
        $this->big = $this->product('big', 'Намет 4', [1 => 800, 2 => 1500, 3 => 2100, 4 => 2600, 5 => 3000]);
    }

    protected function tearDown(): void
    {
        try {
            CarbonImmutable::setTestNow();
        } finally {
            parent::tearDown();
        }
    }

    private function product(string $slug, string $name, array $tiers): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => 'uk', 'name' => $name]);
        $t = RentalTariff::create(['catalogue_product_id' => $p->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
        foreach ($tiers as $day => $price) {
            $t->tiers()->create(['day' => $day, 'price' => $price]);
        }

        return $p;
    }

    private function booking(): RentalBooking
    {
        $client = DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $order = (new CreateOrder)($this->manager, $client, null, [
            ['product_id' => $this->tent->id, 'date_from' => '2030-02-10', 'date_to' => '2030-02-13', 'quantity' => 1],
        ])->order;

        return RentalBooking::where('order_id', $order->id)->sole();
    }

    private function replace(RentalBooking $booking, CatalogueProduct $to): void
    {
        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Інший намет');
        app(AnswerReplacement::class)($offer, OfferAnswer::Accepted, $this->manager, $to);
    }

    private function refusal(RentalBooking $booking, float $amount, bool $another = false): string
    {
        try {
            app(RefundBooking::class)($booking, $this->manager, $amount, null, $another);
        } catch (RefundRefused $e) {
            return $e->getMessage();
        }
        $this->fail("refund of {$amount} was recorded");
    }

    private function refunded(RentalBooking $booking): int
    {
        return (int) round((float) DB::table('rental_booking_refunds')->where('booking_id', $booking->id)->sum('amount') * 100);
    }

    public function test_the_replacement_writes_the_journal_with_both_sums_the_ground_the_actor_and_the_time(): void
    {
        $booking = $this->booking();
        $this->assertEqualsWithDelta(1250.60, (float) $booking->total_price, 0.0001);

        $this->replace($booking, $this->mat);

        $row = DB::table('rental_booking_price_changes')->where('booking_id', $booking->id)->sole();
        $this->assertSame('1250.6000', $row->was_total);
        $this->assertSame('200.0000', $row->now_total);
        $this->assertSame('replacement', $row->reason);
        $this->assertSame($this->manager->id, $row->actor_id);
        $this->assertSame('2030-02-06 10:00:00', $row->changed_at);
    }

    public function test_the_extension_writes_the_journal_too(): void
    {
        $booking = $this->booking();
        $unit = FleetUnit::create(['catalogue_product_id' => $this->tent->id, 'inventory_no' => 'T-1', 'size' => null, 'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01']);
        app(IssueUnit::class)($booking, $unit, $this->manager);

        app(ExtendBooking::class)($booking->fresh(), '2030-02-15', $this->manager, 'Клієнт подзвонив');

        $row = DB::table('rental_booking_price_changes')->where('booking_id', $booking->id)->sole();
        $this->assertSame('extension', $row->reason);
        $this->assertSame('1250.6000', $row->was_total);
        $this->assertGreaterThan((float) $row->was_total, (float) $row->now_total);
        $this->assertSame($this->manager->id, $row->actor_id);
    }

    public function test_after_a_cheaper_replacement_the_difference_can_be_refunded_and_the_ground_is_recorded_and_shown(): void
    {
        $booking = $this->booking();
        $this->replace($booking, $this->mat);
        $this->assertNotSame(BookingStatus::Cancelled, $booking->fresh()->status);

        $refund = app(RefundBooking::class)($booking, $this->manager, 1050.60);

        $this->assertSame('replacement', $refund->fresh()->reason->value);
        $this->assertSame('replacement', DB::table('rental_booking_refunds')->where('booking_id', $booking->id)->value('reason'));
        $this->get(OrderResource::getUrl('view', ['record' => $booking->order_id]))->assertOk()
            ->assertSee('різниця після заміни')->assertSee('Гроші за бронь повернуто');
    }

    public function test_more_than_the_difference_cannot_be_refunded_and_the_text_names_the_difference(): void
    {
        $booking = $this->booking();
        $this->replace($booking, $this->mat);

        $message = $this->refusal($booking, 1051);

        $this->assertStringContainsString('1 051 грн', $message);
        $this->assertStringContainsString('здешевила бронь на 1 051 грн', $message);
        $this->assertStringContainsString('ще можна повернути 1 051 грн', $message);
        $this->assertSame(0, DB::table('rental_booking_refunds')->count());

        app(RefundBooking::class)($booking, $this->manager, 1000);
        $this->assertStringContainsString('уже повернуто 1 000 грн', $this->refusal($booking, 100, true));
        app(RefundBooking::class)($booking, $this->manager, 50.60, null, true);
        $this->assertSame(105060, $this->refunded($booking), 'the sum of parts is exactly the difference');
        $this->assertStringContainsString('ще можна повернути 0 грн', $this->refusal($booking, 0.01, true));
    }

    public function test_the_ceiling_is_read_from_the_journal_not_from_the_total_which_is_overwritten(): void
    {
        $booking = $this->booking();
        $this->replace($booking, $this->mat);
        DB::table('rental_bookings')->where('id', $booking->id)->update(['total_price' => 99999]);

        $this->refusal($booking, 1051);
        $this->assertSame(0, DB::table('rental_booking_refunds')->count());
        app(RefundBooking::class)($booking, $this->manager, 1050.60);
        $this->assertSame(105060, $this->refunded($booking));
    }

    public function test_a_dearer_replacement_opens_no_refund(): void
    {
        $booking = $this->booking();
        $this->replace($booking, $this->big);

        $this->assertStringContainsString('Money is returned for a cancelled booking', $this->refusal($booking, 1));
        $this->assertSame(0, DB::table('rental_booking_refunds')->count());
    }

    public function test_a_booking_never_replaced_and_not_cancelled_still_refuses_as_before(): void
    {
        $this->assertStringContainsString('Money is returned for a cancelled booking', $this->refusal($this->booking(), 1));
    }

    public function test_a_cheaper_then_a_dearer_replacement_nets_out(): void
    {
        $booking = $this->booking();
        $this->replace($booking, $this->mat);
        $this->replace($booking->fresh(), $this->tent);

        $this->assertSame(2, DB::table('rental_booking_price_changes')->where('booking_id', $booking->id)->count());
        $this->assertStringContainsString('Money is returned for a cancelled booking', $this->refusal($booking, 1));
    }

    public function test_an_extension_does_not_open_a_refund(): void
    {
        $booking = $this->booking();
        $unit = FleetUnit::create(['catalogue_product_id' => $this->tent->id, 'inventory_no' => 'T-1', 'size' => null, 'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01']);
        app(IssueUnit::class)($booking, $unit, $this->manager);
        app(ExtendBooking::class)($booking->fresh(), '2030-02-15', $this->manager, 'Клієнт подзвонив');

        $this->assertStringContainsString('Money is returned for a cancelled booking', $this->refusal($booking, 1));
        $this->assertFalse(RefundBooking::isOpenFor($booking->fresh()));
        $this->assertSame(0, DB::table('rental_booking_refunds')->count());
    }

    public function test_an_extension_after_a_cheaper_replacement_does_not_move_the_ceiling(): void
    {
        $booking = $this->booking();
        $this->replace($booking, $this->mat);
        $unit = FleetUnit::create(['catalogue_product_id' => $this->mat->id, 'inventory_no' => 'M-1', 'size' => null, 'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01']);
        app(IssueUnit::class)($booking->fresh(), $unit, $this->manager);
        app(ExtendBooking::class)($booking->fresh(), '2030-02-16', $this->manager, 'Клієнт подзвонив');

        $this->refusal($booking, 1051);
        app(RefundBooking::class)($booking, $this->manager, 1050.60);
        $this->assertSame(105060, $this->refunded($booking));
    }

    public function test_cancelling_after_the_replacement_counts_what_the_client_paid_and_keeps_the_sum_of_refunds_below_it(): void
    {
        $booking = $this->booking();
        $this->replace($booking, $this->mat);
        app(RefundBooking::class)($booking, $this->manager, 1050.60);
        app(CancelBooking::class)($booking->fresh(), $this->manager, CancellationKind::ForceMajeure, 'Намет згорів');

        $message = $this->refusal($booking->fresh(), 201, true);
        $this->assertStringContainsString('бронь коштує 1 251 грн', $message, 'what was paid: 200 now plus 1050.60 taken off');
        $this->assertStringContainsString('ще можна повернути 200 грн', $message);

        $second = app(RefundBooking::class)($booking->fresh(), $this->manager, 200, null, true);
        $this->assertSame('cancellation', $second->fresh()->reason->value);
        $this->assertSame(125060, $this->refunded($booking));
    }

    public function test_the_screen_offers_the_refund_only_where_a_replacement_made_the_booking_cheaper(): void
    {
        $cheaper = $this->booking();
        $this->replace($cheaper, $this->mat);
        $dearer = $this->booking();
        $this->replace($dearer, $this->big);
        $plain = $this->booking();
        $page = fn (RentalBooking $b) => Livewire::test(ListBookingIssuance::class)->filterTable('status', $b->fresh()->status->value);

        $page($cheaper)->assertActionVisible(TestAction::make('refund')->table($cheaper))
            ->assertActionHidden(TestAction::make('refund')->table($dearer))
            ->assertActionHidden(TestAction::make('refund')->table($plain));

        $page($cheaper)->callAction(TestAction::make('refund')->table($cheaper), ['amount' => 1000])->assertHasNoActionErrors();
        $this->assertSame(100000, $this->refunded($cheaper));
    }

    public function test_the_issuance_page_opens_over_http_with_a_replaced_booking(): void
    {
        $booking = $this->booking();
        $this->replace($booking, $this->mat);

        $this->get(ListBookingIssuance::getUrl())->assertOk();
    }
}
