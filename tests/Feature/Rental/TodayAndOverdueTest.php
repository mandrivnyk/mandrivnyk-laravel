<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\ReceiveBooking;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Fleet\Overdue;
use App\Modules\Rental\Models\CatalogueProduct;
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
 * P-214: three quick cuts of the issuance screen (issue today, return today, overdue) and the words
 * "прострочено на N днів" in the row. Today is frozen at 2030-02-06; every cut is tried on yesterday, today and tomorrow.
 */
class TodayAndOverdueTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private CatalogueProduct $tent;

    private Location $location;

    private int $units = 0;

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

    private function booking(string $from, string $to): RentalBooking
    {
        $client = DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $order = (new CreateOrder)($this->manager, $client, null, [['product_id' => $this->tent->id, 'date_from' => $from, 'date_to' => $to, 'quantity' => 1]])->order;

        return RentalBooking::where('order_id', $order->id)->sole();
    }

    private function issued(string $from, string $to): RentalBooking
    {
        $booking = $this->booking($from, $to);
        $unit = FleetUnit::create([
            'catalogue_product_id' => $this->tent->id, 'inventory_no' => 'T-'.(++$this->units),
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
        app(IssueUnit::class)($booking, $unit, $this->manager);

        return $booking->fresh();
    }

    private function page(string $status, array $on = [])
    {
        $page = Livewire::test(ListBookingIssuance::class)->filterTable('status', $status);
        foreach ($on as $name) {
            $page->filterTable($name, true);
        }

        return $page;
    }

    public function test_issue_today_keeps_the_bookings_that_start_today_and_not_yesterday_or_tomorrow(): void
    {
        $yesterday = $this->booking('2030-02-05', '2030-02-08');
        $today = $this->booking('2030-02-06', '2030-02-08');
        $tomorrow = $this->booking('2030-02-07', '2030-02-08');
        $issuedToday = $this->issued('2030-02-06', '2030-02-08');

        $this->page('request', ['issue_today'])
            ->assertCanSeeTableRecords([$today])
            ->assertCanNotSeeTableRecords([$yesterday, $tomorrow, $issuedToday]);
    }

    public function test_return_today_keeps_the_issued_that_end_today_and_not_yesterday_or_tomorrow(): void
    {
        $yesterday = $this->issued('2030-02-01', '2030-02-05');
        $today = $this->issued('2030-02-01', '2030-02-06');
        $tomorrow = $this->issued('2030-02-01', '2030-02-07');

        $this->page('issued', ['return_today'])
            ->assertCanSeeTableRecords([$today])
            ->assertCanNotSeeTableRecords([$yesterday, $tomorrow]);
    }

    public function test_overdue_keeps_the_issued_whose_planned_end_is_before_today_only(): void
    {
        $yesterday = $this->issued('2030-02-01', '2030-02-05');
        $today = $this->issued('2030-02-01', '2030-02-06');
        $tomorrow = $this->issued('2030-02-01', '2030-02-07');

        $this->page('issued', ['overdue'])
            ->assertCanSeeTableRecords([$yesterday])
            ->assertCanNotSeeTableRecords([$today, $tomorrow]);
    }

    public function test_a_booking_that_was_handed_back_and_waits_for_inspection_is_not_overdue_on_the_screen(): void
    {
        $late = $this->issued('2030-02-01', '2030-02-03');
        app(ReceiveBooking::class)($late, $this->manager);
        $this->assertSame(BookingStatus::Returned, $late->fresh()->status);

        $this->page('returned', ['overdue'])->assertCanNotSeeTableRecords([$late]);
    }

    public function test_with_every_cut_off_the_screen_shows_exactly_what_it_showed_before(): void
    {
        $this->booking('2030-02-06', '2030-02-08');
        $a = $this->issued('2030-02-01', '2030-02-05');
        $b = $this->issued('2030-02-01', '2030-02-06');
        $c = $this->issued('2030-02-01', '2030-02-09');

        $plain = Livewire::test(ListBookingIssuance::class)->assertCanSeeTableRecords([$a, $b, $c]);
        $this->assertSame(
            3,
            $plain->instance()->getTableRecords()->count(),
            'issued is the default, and the cuts add nothing to it',
        );

        $off = Livewire::test(ListBookingIssuance::class)
            ->filterTable('issue_today', false)->filterTable('return_today', false)->filterTable('overdue', false);
        $this->assertSame(
            $plain->instance()->getTableRecords()->pluck('id')->sort()->values()->all(),
            $off->instance()->getTableRecords()->pluck('id')->sort()->values()->all(),
        );
    }

    public function test_the_row_says_in_words_how_many_days_it_is_late(): void
    {
        $this->issued('2030-02-01', '2030-02-03');
        $this->issued('2030-02-01', '2030-02-05');
        $this->issued('2030-02-01', '2030-02-06');

        $this->page('issued')
            ->assertSeeHtml('Прострочено на 3 дні.')
            ->assertSeeHtml('Прострочено на 1 день.')
            ->assertSeeHtml('«Ще» → «Продовжити»');
        $this->assertSame(2, substr_count($this->get('/admin/booking-issuance?filters[status][value]=issued')->assertOk()->getContent(), 'Клієнт зазвичай продовжує'));
    }

    public function test_a_real_request_with_the_cut_on_shows_the_late_row_with_its_words(): void
    {
        $late = $this->issued('2030-02-01', '2030-02-03');
        $this->issued('2030-02-01', '2030-02-09');

        $this->get('/admin/booking-issuance?filters[status][value]=issued&filters[overdue][isActive]=true')
            ->assertOk()
            ->assertSee('Прострочено на 3 дні.', false)
            ->assertSee('Сьогодні видати')
            ->assertSee('Сьогодні повернути');
        $this->get('/admin/booking-issuance?filters[status][value]=issued&filters[overdue][isActive]=true')
            ->assertSee('>'.$late->id.'<', false);
    }

    public function test_the_late_row_offers_the_same_extension_and_it_ends_the_lateness(): void
    {
        $late = $this->issued('2030-02-01', '2030-02-03');

        $this->page('issued', ['overdue'])
            ->assertActionVisible(TestAction::make('extend')->table($late))
            ->callAction(TestAction::make('extend')->table($late), ['date_to' => '2030-02-10', 'reason' => 'Клієнт подзвонив'])
            ->assertHasNoActionErrors();

        $this->page('issued', ['overdue'])->assertCanNotSeeTableRecords([$late->fresh()]);
    }

    public function test_the_words_for_days_agree_with_the_number(): void
    {
        $words = fn (int $n) => Overdue::daysWords($n);
        $this->assertSame(
            ['1 день', '2 дні', '4 дні', '5 днів', '11 днів', '14 днів', '21 день', '22 дні', '25 днів', '111 днів'],
            array_map($words, [1, 2, 4, 5, 11, 14, 21, 22, 25, 111]),
        );
    }

    public function test_the_screen_costs_the_same_queries_with_late_rows_on_it(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListBookingIssuance::class)->filterTable('status', 'issued')->assertSee('Прострочено на 3 дні');
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->issued('2030-02-01', '2030-02-03');
        $count();
        $one = $count();
        for ($i = 0; $i < 4; $i++) {
            $this->issued('2030-02-01', '2030-02-03');
        }
        $five = $count();
        fwrite(STDERR, "\nP-214 queries: {$one} / {$five}\n");

        $this->assertSame($one, $five, 'the number of queries does not grow with the bookings on the screen');
    }
}
