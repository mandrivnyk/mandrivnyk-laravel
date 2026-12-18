<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Actions\ExtendBooking;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\Occupancy;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\TestCase;

/**
 * P-176: the "Продовжити" button of the issuance screen. A real request for the button's presence
 * and for who sees it; Livewire for the modal and the sentence the manager reads afterwards.
 */
class ExtendBookingScreenTest extends TestCase
{
    use AssertsNotificationBody;
    use RefreshDatabase;

    private User $manager;

    private CatalogueProduct $tent;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));

        CarbonImmutable::setTestNow('2030-02-06 10:00:00');
        $this->location = Location::create(['code' => 'shop', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'м.Буча', 'is_active' => true]);
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
        $this->tent = CatalogueProduct::create(['slug' => 'tent', 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => true]);
        $tariff = RentalTariff::create(['catalogue_product_id' => $this->tent->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 3, 'weekend_mode' => null]);
        foreach ([1 => 500, 2 => 900, 3 => 1250] as $day => $price) {
            $tariff->tiers()->create(['day' => $day, 'price' => $price]);
        }
    }

    protected function tearDown(): void
    {
        try {
            CarbonImmutable::setTestNow();
        } finally {
            parent::tearDown();
        }
    }

    private function booking(string $from = '2030-02-05', string $to = '2030-02-08'): RentalBooking
    {
        $client = DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $order = (new CreateOrder)($this->manager, $client, null, [['product_id' => $this->tent->id, 'date_from' => $from, 'date_to' => $to, 'quantity' => 1]])->order;

        return RentalBooking::where('order_id', $order->id)->sole();
    }

    private function issue(RentalBooking $booking, string $no): FleetUnit
    {
        $unit = FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => $no,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
        app(IssueUnit::class)($booking, $unit, $this->manager);

        return $unit;
    }

    public function test_a_real_request_shows_the_button_for_an_issued_booking_only(): void
    {
        $this->get('/admin/booking-issuance?filters[status][value]=issued')->assertOk()->assertDontSee('Продовжити');

        $issued = $this->booking();
        $this->issue($issued, 'T-1');
        $this->booking();

        $this->get('/admin/booking-issuance?filters[status][value]=issued')->assertOk()->assertSee('Продовжити');
        $this->get('/admin/booking-issuance?filters[status][value]=request')->assertOk()->assertDontSee('Продовжити');
    }

    public function test_the_button_is_visible_for_issued_and_hidden_for_every_other_status(): void
    {
        $issued = $this->booking();
        $this->issue($issued, 'T-1');
        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued')->assertActionVisible(TestAction::make('extend')->table($issued));

        foreach ([BookingStatus::Request, BookingStatus::Returned, BookingStatus::Cancelled] as $status) {
            $other = $this->booking();
            $other->update(['status' => $status]);
            Livewire::test(ListBookingIssuance::class)->filterTable('status', $status->value)->assertActionHidden(TestAction::make('extend')->table($other));
        }
    }

    public function test_a_stranger_cannot_extend(): void
    {
        $booking = $this->booking();
        $this->issue($booking, 'T-1');

        $this->assertTrue($this->manager->can('extend', $booking));
        $this->assertFalse(User::factory()->staff()->create()->can('extend', $booking));
    }

    public function test_the_manager_extends_and_reads_the_new_sum_and_the_clash(): void
    {
        $booking = $this->booking();
        $this->issue($booking, 'T-1');

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued')
            ->callAction(TestAction::make('extend')->table($booking), ['date_to' => '2030-02-12', 'reason' => 'Клієнт подзвонив'])
            ->assertHasNoActionErrors()
            ->assertNotified('Продовжено до 12.02.2030');

        $this->assertSame('2030-02-12', $booking->fresh()->date_to->toDateString());
        $this->assertSame('2030-02-12', Occupancy::sole()->planned_to->toDateString());
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
    }

    public function test_the_screen_says_why_when_the_extension_would_take_the_total_below_zero(): void
    {
        $booking = $this->booking();
        $this->issue($booking, 'T-1');
        $item = OrderItem::where('rental_booking_id', $booking->id)->sole();
        (new EditOrder)($this->manager, Order::find($booking->order_id), [[
            'item_id' => $item->id, 'product_id' => $this->tent->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1,
        ]], null, null, '1250', 'student');
        $this->tent->tariff->tiers()->where('day', 3)->update(['price' => 100]);

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued')
            ->callAction(TestAction::make('extend')->table($booking), ['date_to' => '2030-02-09', 'reason' => 'Клієнт подзвонив'])
            ->assertNotified('Не продовжено');

        $this->assertSame('2030-02-08', $booking->fresh()->date_to->toDateString());
        $this->assertSame('0.0000', Order::find($booking->order_id)->total_amount);
    }

    public function test_the_sentence_names_the_sum_and_the_clash_in_whole_hryvnias(): void
    {
        $booking = $this->booking();
        $this->issue($booking, 'T-1');
        $other = $this->booking('2030-02-10', '2030-02-11');
        $done = app(ExtendBooking::class)($booking->fresh(), '2030-02-12', $this->manager, 'ще день');

        $sentence = BookingIssuanceResource::extensionSentence($done);
        $this->assertStringContainsString('Ці дні вже обіцяні іншим', $sentence);
        $this->assertStringContainsString("бронь {$other->id} (10.02 — 11.02.2030)", $sentence);
        $this->assertStringContainsString('грн', $sentence);
        $this->assertStringNotContainsString('.00', $sentence, 'whole hryvnias only');
    }

    public function test_a_date_that_is_not_later_is_refused_by_the_form_and_writes_nothing(): void
    {
        $booking = $this->booking();
        $this->issue($booking, 'T-1');

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued')
            ->callAction(TestAction::make('extend')->table($booking), ['date_to' => '2030-02-08', 'reason' => 'x']);

        $this->assertSame('2030-02-08', $booking->fresh()->date_to->toDateString());
        $this->assertSame('2030-02-08', Occupancy::sole()->planned_to->toDateString());
    }

    /** P-211: found on P-205 — the body of the refusal can become "Щось не так" and the title still matches. */
    public function test_the_refusal_on_the_screen_shows_the_action_and_the_figures(): void
    {
        $booking = $this->booking();
        $this->issue($booking, 'T-1');
        $item = OrderItem::where('rental_booking_id', $booking->id)->sole();
        (new EditOrder)($this->manager, Order::find($booking->order_id), [[
            'item_id' => $item->id, 'product_id' => $this->tent->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1,
        ]], null, null, '1250', 'student');
        $this->tent->tariff->tiers()->where('day', 3)->update(['price' => 100]);

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued')
            ->callAction(TestAction::make('extend')->table($booking), ['date_to' => '2030-02-09', 'reason' => 'Клієнт подзвонив']);

        $this->assertNotificationBody('Не продовжено', 'Продовження прокату', 'замовлення не може коштувати менше за нуль', 'Нічого не змінено; зменште знижку');
    }

    public function test_the_notification_of_an_extension_names_the_sums_and_says_when_nobody_else_is_booked(): void
    {
        $booking = $this->booking();
        $this->issue($booking, 'T-1');

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued')
            ->callAction(TestAction::make('extend')->table($booking), ['date_to' => '2030-02-12', 'reason' => 'Клієнт подзвонив']);

        $this->assertNotificationBody('Продовжено до 12.02.2030', 'Сума: ', ' → ', 'Інших броней на ці дні немає.');
    }

    public function test_the_notification_of_an_extension_names_the_bookings_it_now_overlaps_and_leaves_them_to_the_manager(): void
    {
        $booking = $this->booking();
        $this->issue($booking, 'T-1');
        $other = $this->booking('2030-02-10', '2030-02-11');

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued')
            ->callAction(TestAction::make('extend')->table($booking), ['date_to' => '2030-02-12', 'reason' => 'Клієнт подзвонив']);

        $this->assertNotificationBody('Продовжено до 12.02.2030', 'Ці дні вже обіцяні іншим, їх не чіпали, вирішує менеджер', "бронь {$other->id} (10.02 — 11.02.2030)");
    }
}
