<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Filament\Resources\Orders\Pages\CreateOrder as CreateOrderPage;
use App\Modules\Rental\Availability\BookingConflicts;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Pages\LostDemandScreen;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalLostDemand;
use App\Modules\Rental\Models\RentalTariff;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-194 / ADR 0010 item 5: a collision that was shown is remembered. The rules: only a real
 * shortfall (asked + the busiest day's taken > capacity) is recorded; the same manager on the same
 * model folds into one row; a booking saved afterwards is not a loss; nothing about the client is stored.
 */
class LostDemandTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    private Location $location;

    private User $manager;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->orderId = $this->realOrderId();
        $this->manager = User::factory()->fullAccess()->create();
        $this->actingAs($this->manager);
    }

    private function product(string $slug = 'tent', ?int $capacity = 2): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => true, 'servicing_days' => 1, 'tracks_units' => false, 'fleet_capacity' => $capacity]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => 'uk', 'name' => "Намет {$slug}"]);
        $t = RentalTariff::create(['catalogue_product_id' => $p->id, 'currency' => 'UAH', 'price_next' => 100, 'tier_count' => 1, 'weekend_mode' => null]);
        $t->tiers()->create(['day' => 1, 'price' => 500]);

        return $p;
    }

    private function booking(CatalogueProduct $p, string $from, string $to, int $q, BookingStatus $s = BookingStatus::Paid): RentalBooking
    {
        return RentalBooking::create([
            'order_id' => $this->orderId, 'catalogue_product_id' => $p->id, 'quantity' => $q, 'date_from' => $from, 'date_to' => $to,
            'billed_days' => 1, 'is_weekend' => false, 'unit_price' => 1, 'total_price' => 1,
            'status' => $s, 'channel' => 'site', 'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function screen(): LostDemandScreen
    {
        $screen = new LostDemandScreen;
        $screen->mount();

        return $screen;
    }

    private function look(CatalogueProduct $p, string $from, string $to, int $q = 1): ?array
    {
        return OrderFormPresenter::line($p->id, $from, $to, $q);
    }

    public function test_a_shown_shortfall_leaves_a_row_with_the_numbers(): void
    {
        $p = $this->product();
        $this->booking($p, '2030-03-01', '2030-03-05', 2);

        $this->look($p, '2030-03-03', '2030-03-04', 1);

        $row = RentalLostDemand::sole();
        $this->assertSame(
            [$p->id, '2030-03-03', '2030-03-04', 1, 2, 2, 1, $this->manager->id, 'open'],
            [$row->catalogue_product_id, $row->date_from->toDateString(), $row->date_to->toDateString(), $row->asked, $row->taken, $row->capacity, $row->shortfall, $row->actor_id, $row->outcome],
        );
        $this->assertNotNull($row->last_seen_at);
    }

    public function test_an_overlap_with_room_left_is_shown_but_not_recorded(): void
    {
        $p = $this->product(capacity: 3);
        $this->booking($p, '2030-03-01', '2030-03-05', 2);

        $line = $this->look($p, '2030-03-03', '2030-03-04', 1);

        $this->assertCount(1, $line['conflicts'], 'the form still lists the overlap');
        $this->assertSame(0, RentalLostDemand::count());
    }

    public function test_an_unknown_capacity_records_nothing(): void
    {
        $p = $this->product(capacity: null);
        $this->booking($p, '2030-03-01', '2030-03-05', 5);

        $this->look($p, '2030-03-03', '2030-03-04', 5);

        $this->assertSame(0, RentalLostDemand::count());
    }

    public function test_the_busiest_day_counts_not_the_sum_of_bookings_that_do_not_meet(): void
    {
        $p = $this->product(capacity: 2);
        $this->booking($p, '2030-03-01', '2030-03-03', 1);
        $this->booking($p, '2030-03-04', '2030-03-06', 1);

        $this->look($p, '2030-03-02', '2030-03-05', 1);
        $this->assertSame(0, RentalLostDemand::count(), 'one at a time plus one asked fits in two');

        $this->look($p, '2030-03-02', '2030-03-05', 2);
        $this->assertSame(1, RentalLostDemand::sole()->shortfall);
    }

    public function test_returned_and_cancelled_bookings_take_nothing(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1, BookingStatus::Returned);
        $this->booking($p, '2030-03-01', '2030-03-05', 1, BookingStatus::Cancelled);

        $this->look($p, '2030-03-02', '2030-03-03', 1);

        $this->assertSame(0, RentalLostDemand::count());
    }

    public function test_changing_the_dates_three_times_within_the_hour_is_one_row_that_tells_the_last_view(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-31', 1);

        $this->look($p, '2030-03-02', '2030-03-03', 1);
        $this->travel(10)->minutes();
        $this->look($p, '2030-03-02', '2030-03-04', 1);
        $this->travel(10)->minutes();
        $this->look($p, '2030-03-05', '2030-03-09', 1);

        $row = RentalLostDemand::sole();
        $this->assertSame('2030-03-05', $row->date_from->toDateString());
        $this->assertSame('2030-03-09', $row->date_to->toDateString());
    }

    public function test_the_same_screen_rendering_the_same_line_again_is_not_a_second_row(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-31', 1);

        $this->look($p, '2030-03-02', '2030-03-03', 1);
        $this->look($p, '2030-03-02', '2030-03-03', 1);

        $this->assertSame(1, RentalLostDemand::count());
    }

    public function test_the_same_dates_later_the_same_day_fold_but_other_dates_after_the_hour_do_not(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-31', 1);
        $this->travelTo(now()->startOfDay()->addHours(8));

        $this->look($p, '2030-03-02', '2030-03-03', 1);
        $this->travel(3)->hours();
        $this->look($p, '2030-03-02', '2030-03-03', 1);
        $this->assertSame(1, RentalLostDemand::count(), 'back to the same dates, same day: the same demand');

        $this->look($p, '2030-03-10', '2030-03-12', 1);
        $this->assertSame(1, RentalLostDemand::count(), 'inside the hour of the last look: still changing dates');

        $this->travel(2)->hours();
        $this->look($p, '2030-03-20', '2030-03-22', 1);
        $this->assertSame(2, RentalLostDemand::count(), 'other dates after the hour: a new demand');
    }

    public function test_another_manager_or_another_model_is_another_row(): void
    {
        $p = $this->product('a', 1);
        $q = $this->product('b', 1);
        $this->booking($p, '2030-03-01', '2030-03-31', 1);
        $this->booking($q, '2030-03-01', '2030-03-31', 1);

        $this->look($p, '2030-03-02', '2030-03-03', 1);
        $this->look($q, '2030-03-02', '2030-03-03', 1);
        $this->actingAs(User::factory()->fullAccess()->create());
        $this->look($p, '2030-03-02', '2030-03-03', 1);

        $this->assertSame(3, RentalLostDemand::count());
    }

    public function test_moving_to_free_dates_clears_the_row_and_the_report_does_not_count_it(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);

        $this->look($p, '2030-03-02', '2030-03-03', 1);
        $this->look($p, '2030-04-02', '2030-04-03', 1);

        $this->assertSame('cleared', RentalLostDemand::sole()->outcome);
        $this->assertSame([], $this->screen()->rows());
    }

    public function test_a_line_saved_as_it_was_is_not_a_new_demand(): void
    {
        $p = $this->product(capacity: 1);
        $other = $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $order = (new CreateOrder)($this->manager, Client::create(['name' => 'X', 'source_site' => 'prokat'])->id, null, [
            ['product_id' => $p->id, 'date_from' => '2030-04-01', 'date_to' => '2030-04-02', 'quantity' => 1],
        ])->order;
        $item = $order->items()->sole();
        RentalBooking::query()->where('order_id', $order->id)->update(['date_from' => '2030-03-02', 'date_to' => '2030-03-03']);
        $this->assertNotNull($other);

        OrderFormPresenter::line($p->id, '2030-03-02', '2030-03-03', 1, $order->id, $item->id);
        $this->assertSame(0, RentalLostDemand::count(), 'saved as it is: the form shows the line, the demand is not new');

        OrderFormPresenter::line($p->id, '2030-03-02', '2030-03-03', 1, $order->id, null);
        $this->assertSame(1, RentalLostDemand::count(), 'the same line as a new one is a view of a demand');
    }

    public function test_a_booking_saved_afterwards_over_the_period_is_not_a_loss_but_a_booking_elsewhere_is(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $client = Client::create(['name' => 'X', 'source_site' => 'prokat']);

        $this->look($p, '2030-03-02', '2030-03-03', 1);
        (new CreateOrder)($this->manager, $client->id, null, [
            ['product_id' => $p->id, 'date_from' => '2030-06-01', 'date_to' => '2030-06-02', 'quantity' => 1],
        ]);
        $this->assertSame('open', RentalLostDemand::sole()->outcome, 'a booking of the model at other dates settles nothing');

        (new CreateOrder)($this->manager, $client->id, null, [
            ['product_id' => $p->id, 'date_from' => '2030-03-02', 'date_to' => '2030-03-03', 'quantity' => 1],
        ]);
        $this->assertSame('booked', RentalLostDemand::sole()->outcome);
        $this->assertSame([], $this->screen()->rows(), 'booked anyway: not on the list of purchases');
    }

    public function test_a_line_changed_in_an_edit_over_the_period_settles_the_row(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $client = Client::create(['name' => 'X', 'source_site' => 'prokat']);
        $order = (new CreateOrder)($this->manager, $client->id, null, [
            ['product_id' => $p->id, 'date_from' => '2030-06-01', 'date_to' => '2030-06-02', 'quantity' => 1],
        ])->order;
        $itemId = $order->items()->sole()->id;

        OrderFormPresenter::line($p->id, '2030-03-02', '2030-03-03', 1, $order->id, $itemId);
        $this->assertSame('open', RentalLostDemand::sole()->outcome);

        (new EditOrder)($this->manager, $order, [
            ['item_id' => $itemId, 'product_id' => $p->id, 'date_from' => '2030-03-02', 'date_to' => '2030-03-03', 'quantity' => 1],
        ]);

        $this->assertSame('booked', RentalLostDemand::sole()->outcome);
    }

    public function test_the_booking_of_another_manager_does_not_settle_this_ones_row(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $this->look($p, '2030-03-02', '2030-03-03', 1);

        (new CreateOrder)(User::factory()->fullAccess()->create(), Client::create(['name' => 'X', 'source_site' => 'prokat'])->id, null, [
            ['product_id' => $p->id, 'date_from' => '2030-03-02', 'date_to' => '2030-03-03', 'quantity' => 1],
        ]);

        $this->assertSame('open', RentalLostDemand::sole()->outcome);
    }

    public function test_the_row_has_no_column_for_a_person_and_no_client_text_in_it(): void
    {
        $columns = Schema::getColumnListing('rental_lost_demand');
        foreach (['name', 'phone', 'email', 'client', 'customer', 'order_id', 'note'] as $bad) {
            foreach ($columns as $c) {
                $this->assertStringNotContainsString($bad, $c);
            }
        }

        $client = Client::create(['name' => 'Тетяна Унікальна', 'phone' => '+380671234567', 'email' => 'secret@example.test', 'source_site' => 'prokat']);
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $this->look($p, '2030-03-02', '2030-03-03', 1);
        $order = (new CreateOrder)($this->manager, $client->id, null, [['product_id' => $p->id, 'date_from' => '2030-07-01', 'date_to' => '2030-07-02', 'quantity' => 1]])->order;
        $this->assertNotNull($order);

        $dump = json_encode(RentalLostDemand::query()->get()->toArray(), JSON_UNESCAPED_UNICODE);
        foreach (['Тетяна', '380671234567', 'secret@example.test'] as $needle) {
            $this->assertStringNotContainsString($needle, $dump);
        }
    }

    public function test_the_conflicts_the_form_shows_do_not_depend_on_the_fleet(): void
    {
        $p = $this->product(capacity: 100);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $with = $this->look($p, '2030-03-03', '2030-03-04', 1)['conflicts'];

        $p->forceFill(['fleet_capacity' => null])->save();
        $without = $this->look($p, '2030-03-03', '2030-03-04', 1)['conflicts'];

        $this->assertSame($with, $without);
        $this->assertCount(1, $with);
        $this->assertCount(1, (new BookingConflicts)->find($p->id, CarbonImmutable::parse('2030-03-03'), CarbonImmutable::parse('2030-03-04')));
    }

    public function test_the_create_form_records_the_shortfall_when_rendered_and_still_saves(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);

        Livewire::test(CreateOrderPage::class)
            ->fillForm(['shared_from' => '2030-03-02', 'shared_to' => '2030-03-03', 'items' => [['product_id' => $p->id, 'quantity' => 1]]])
            ->assertSeeHtml('data-order-conflict');

        $this->assertSame('open', RentalLostDemand::sole()->outcome);
        $this->assertSame(1, RentalLostDemand::sole()->shortfall);
    }

    public function test_the_screen_sums_per_model_by_period_with_largest_not_sum(): void
    {
        $a = $this->product('a', 1);
        $b = $this->product('b', 1);
        $this->booking($a, '2030-03-01', '2030-03-31', 1);
        $this->booking($b, '2030-03-01', '2030-03-31', 1);

        $this->look($a, '2030-03-02', '2030-03-03', 2);
        $this->travel(3)->hours();
        $this->look($a, '2030-03-20', '2030-03-21', 4);
        $this->travel(3)->hours();
        $this->look($a, '2030-03-25', '2030-03-26', 2);
        $this->look($b, '2030-03-02', '2030-03-03', 1);

        $rows = collect($this->screen()->rows())->keyBy('id');
        $this->assertSame(3, $rows[$a->id]['times']);
        $this->assertSame(4, $rows[$a->id]['shortfall'], 'a: asked 4 with 1 taken in a fleet of 1 = 4, the largest, not 2+4+2');
        $this->assertSame(1, $rows[$b->id]['times']);
        $this->assertSame(1, $rows[$b->id]['shortfall']);
        $this->assertSame([$a->id, $b->id], array_column($this->screen()->rows(), 'id'));

        $screen = $this->screen();
        $screen->from = '2020-01-01';
        $screen->to = '2020-01-31';
        $this->assertSame([], $screen->rows(), 'the period selects');
    }

    public function test_the_screen_opens_over_http_for_full_access_and_not_for_staff(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $this->look($p, '2030-03-02', '2030-03-03', 1);

        $this->get('/admin/lost-demand')->assertOk()->assertSee('Чого не вистачало')->assertSee('Намет tent')->assertSeeHtml('data-lost-short="'.$p->id.'"');

        $this->actingAs(User::factory()->staff()->create());
        $this->get('/admin/lost-demand')->assertForbidden();
        $this->assertFalse(LostDemandScreen::canAccess());
    }
}
