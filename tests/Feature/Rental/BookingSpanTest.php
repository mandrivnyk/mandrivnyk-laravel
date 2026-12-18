<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\OccupancyBoard;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\ShopTime;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-281: a stretch of days says its year once. The rule lives in {@see ShopTime::span()}; every place that writes a pair of
 * booking dates calls it. Each test below drives one of those places, so a change of the rule reddens all of them.
 * The extension event note of the journal is deliberately not among them (see SpanSpellingGuardTest).
 */
class BookingSpanTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // P-680: a Livewire test builds the panel WITHOUT its middleware, so nothing pins the
        // language and `app.locale` - `en` - answers `__()`. Over HTTP `SetAdminLocale` pins it
        // from the user, defaulting to `locales.default` (P-671/P-672); this is that same pin.
        app()->setLocale((string) config('locales.default'));
    }

    public function test_one_year_is_said_once(): void
    {
        $this->assertSame('20.08 — 29.08.2026', ShopTime::span('2026-08-20', '2026-08-29'));
        $this->assertSame('20.08 — 29.08.2026', ShopTime::span(now()->setDate(2026, 8, 20), now()->setDate(2026, 8, 29)));
    }

    public function test_different_years_say_both_in_full(): void
    {
        $this->assertSame('29.12.2025 — 03.01.2026', ShopTime::span('2025-12-29', '2026-01-03'));
    }

    public function test_one_day_is_one_date(): void
    {
        $this->assertSame('02.09.2026', ShopTime::span('2026-09-02', '2026-09-02'));
    }

    public function test_the_same_day_and_month_of_different_years_is_not_one_day(): void
    {
        $this->assertSame('02.09.2025 — 02.09.2026', ShopTime::span('2025-09-02', '2026-09-02'));
    }

    public function test_a_missing_end_leaves_the_other_alone(): void
    {
        $this->assertSame('02.09.2026', ShopTime::span('2026-09-02', null));
        $this->assertSame('02.09.2026', ShopTime::span(null, '2026-09-02'));
        $this->assertSame('', ShopTime::span(null, null));
    }

    public function test_the_time_of_a_moment_is_still_written_in_full(): void
    {
        $this->assertSame('22.12.2018 12:07', ShopTime::format(CarbonImmutable::parse('2018-12-22 10:07:48')));
    }

    private function unsaved(string $from, string $to): RentalBooking
    {
        return (new RentalBooking)->forceFill(['date_from' => $from, 'date_to' => $to, 'quantity' => 2, 'order_id' => 77, 'status' => BookingStatus::Paid]);
    }

    public function test_place_1_the_clash_lines_of_the_order_form(): void
    {
        $lines = OrderFormPresenter::conflictLines(new Collection([$this->unsaved('2026-08-20', '2026-08-29'), $this->unsaved('2025-12-29', '2026-01-03'), $this->unsaved('2026-09-02', '2026-09-02')]));

        $this->assertStringStartsWith('20.08 — 29.08.2026, 2 шт., замовлення №77', $lines[0]);
        $this->assertStringStartsWith('29.12.2025 — 03.01.2026, 2 шт.', $lines[1]);
        $this->assertStringStartsWith('02.09.2026, 2 шт.', $lines[2]);
    }

    public function test_place_2_the_free_units_text_of_the_issue_form(): void
    {
        $text = BookingIssuanceResource::freeUnitsText($this->unsaved('2026-08-20', '2026-08-29'), 1, 2);

        $this->assertStringContainsString('20.08 — 29.08.2026', $text);
        $this->assertStringNotContainsString('20.08.2026', $text);
    }

    private function setUpFleet(): array
    {
        $location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->actingAs(User::factory()->fullAccess()->create());
        $tent = CatalogueProduct::create(['slug' => 'tent-a', 'servicing_days' => 1, 'tracks_units' => true]);
        FleetUnit::create(['catalogue_product_id' => $tent->id, 'inventory_no' => 'T-1', 'current_location_id' => $location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01']);
        $booking = RentalBooking::create([
            'order_id' => $this->realOrderId(), 'catalogue_product_id' => $tent->id, 'quantity' => 1, 'date_from' => '2026-08-20', 'date_to' => '2026-08-29',
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1, 'status' => BookingStatus::Paid, 'channel' => 'site',
            'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
        ]);

        return [$tent, $booking];
    }

    public function test_place_4_the_pin_modal_of_the_issuance_screen(): void
    {
        [, $booking] = $this->setUpFleet();

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid')
            ->mountAction(TestAction::make('pin')->table($booking))
            ->assertMountedActionModalSee('Вільних речей на 20.08 — 29.08.2026: 1');
    }

    public function test_place_6_the_period_in_the_panel_of_the_occupancy_board(): void
    {
        [$tent] = $this->setUpFleet();
        $clientId = DB::table('clients')->insertGetId(['name' => 'Іван Петренко', 'phone' => '0507770011', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $orderId = DB::table('orders')->insertGetId([
            'site' => 'prokat', 'customer_id' => $clientId, 'number' => 50123, 'status' => 'request', 'channel' => 'phone',
            'currency' => 'UAH', 'total_amount' => 1500, 'discount_amount' => 0, 'shipping_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $location = Location::firstOrFail();
        foreach ([['2026-10-05', '2026-10-08'], ['2026-10-06', '2026-10-06']] as [$from, $to]) {
            RentalBooking::create([
                'order_id' => $orderId, 'catalogue_product_id' => $tent->id, 'quantity' => 1, 'date_from' => $from, 'date_to' => $to,
                'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1, 'status' => BookingStatus::Paid, 'channel' => 'site',
                'pickup_location_id' => $location->id, 'return_location_id' => $location->id,
            ]);
        }

        $html = Livewire::test(OccupancyBoard::class)->set('month', '2026-10')->call('select', $tent->id, '2026-10-06')->html();

        $this->assertStringContainsString('<dt>Період</dt><dd>05.10 — 08.10.2026</dd>', $html);
    }
}
