<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Rental\Actions\CancelBooking;
use App\Modules\Rental\Actions\RefundBooking;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Exceptions\RefundRefused;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-186: one booking, one refund, and never above what the booking costs. The rules are in the action
 * (inside the transaction, after the lock), so every test calls the action or presses the button a
 * second time: a hidden button would not make any of them pass.
 */
class RefundOnceTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private User $manager;

    private Location $location;

    private CatalogueProduct $tent;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->orderId = $this->realOrderId();
        $this->manager = User::factory()->fullAccess()->create(['name' => 'Олена']);
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent-186', 'servicing_days' => 1, 'tracks_units' => true]);
    }

    private function cancelled(float $total = 1500): RentalBooking
    {
        $booking = RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => $this->tent->id,
            'quantity' => 1, 'date_from' => '2026-10-05', 'date_to' => '2026-10-07',
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => $total,
            'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
        app(CancelBooking::class)($booking, $this->manager, CancellationKind::ForceMajeure, 'Форсмажор');

        return $booking;
    }

    private function refusal(RentalBooking $booking, float $amount): string
    {
        try {
            app(RefundBooking::class)($booking, $this->manager, $amount);
        } catch (RefundRefused $e) {
            return $e->getMessage();
        }
        $this->fail("refund of {$amount} was recorded");
    }

    public function test_the_second_refund_is_refused_and_names_the_first(): void
    {
        $this->travelTo('2026-10-09 12:30:00');
        $booking = $this->cancelled();
        app(RefundBooking::class)($booking, $this->manager, 1000);

        $message = $this->refusal($booking, 500);

        $this->assertStringContainsString('09.10.2026 12:30', $message);
        $this->assertStringContainsString('1 000 грн', $message);
        $this->assertStringContainsString('Олена', $message);
        $this->assertSame(1, DB::table('rental_booking_refunds')->count());
        $this->assertSame(1, DB::table('order_events')->where('type', 'money_refunded')->count());
    }

    public function test_the_same_amount_twice_is_the_double_click_and_is_refused(): void
    {
        $booking = $this->cancelled();
        app(RefundBooking::class)($booking, $this->manager, 1500);
        $this->refusal($booking, 1500);

        $this->assertSame(1, DB::table('rental_booking_refunds')->count());
    }

    public function test_the_rule_is_per_booking_another_booking_still_refunds(): void
    {
        $a = $this->cancelled();
        $b = $this->cancelled();
        app(RefundBooking::class)($a, $this->manager, 1500);
        app(RefundBooking::class)($b, $this->manager, 1500);

        $this->assertSame(2, DB::table('rental_booking_refunds')->count());
    }

    public function test_above_the_cost_is_refused_with_both_numbers(): void
    {
        $booking = $this->cancelled(1500);
        $message = $this->refusal($booking, 1501);

        $this->assertStringContainsString('1 501 грн', $message);
        $this->assertStringContainsString('1 500 грн', $message);
        $this->assertSame(0, DB::table('rental_booking_refunds')->count());
        $this->assertSame(0, DB::table('order_events')->where('type', 'money_refunded')->count());
    }

    public function test_the_whole_cost_and_a_part_of_it_pass_and_a_kopeck_above_does_not(): void
    {
        $whole = $this->cancelled(1500.5);
        app(RefundBooking::class)($whole, $this->manager, 1500.5);
        $this->assertSame('1500.50', DB::table('rental_booking_refunds')->where('booking_id', $whole->id)->value('amount'));

        $part = $this->cancelled(1500);
        app(RefundBooking::class)($part, $this->manager, 400);
        $this->assertSame('400.00', DB::table('rental_booking_refunds')->where('booking_id', $part->id)->value('amount'));

        $over = $this->cancelled(1500);
        $this->refusal($over, 1500.01);
        $this->assertSame(0, DB::table('rental_booking_refunds')->where('booking_id', $over->id)->count());
    }

    public function test_an_unknown_cost_is_not_permission(): void
    {
        $booking = $this->cancelled(0);
        $message = $this->refusal($booking, 100);

        $this->assertStringContainsString('невідома', $message);
        $this->assertSame(0, DB::table('rental_booking_refunds')->count());
    }

    public function test_each_refusal_has_its_own_text(): void
    {
        $this->travelTo('2026-10-09 12:30:00');
        $booking = $this->cancelled(1500);
        $above = $this->refusal($booking, 2000);
        $unknown = $this->refusal($this->cancelled(0), 100);
        app(RefundBooking::class)($booking, $this->manager, 100);
        $again = $this->refusal($booking, 100);

        $this->assertCount(3, array_unique([$above, $unknown, $again]));
    }

    public function test_pressing_the_button_twice_refuses_the_second_and_says_why(): void
    {
        $booking = $this->cancelled();
        $page = fn () => Livewire::test(ListBookingIssuance::class)->filterTable('status', 'cancelled');

        $page()->callAction(TestAction::make('refund')->table($booking), ['amount' => 700])->assertHasNoActionErrors()->assertNotified('Повернення записано');
        $page()->callAction(TestAction::make('refund')->table($booking), ['amount' => 700])->assertNotified('Не записано');

        $this->assertSame(1, DB::table('rental_booking_refunds')->count());
        $this->assertSame('700.00', DB::table('rental_booking_refunds')->sole()->amount);
    }

    public function test_the_button_over_the_cost_is_refused_on_the_screen(): void
    {
        $booking = $this->cancelled(1500);
        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'cancelled')
            ->callAction(TestAction::make('refund')->table($booking), ['amount' => 9999])->assertNotified('Не записано');

        $this->assertSame(0, DB::table('rental_booking_refunds')->count());
    }
}
