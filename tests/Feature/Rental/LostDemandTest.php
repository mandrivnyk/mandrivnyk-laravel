<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Filament\OrderFormPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Filament\Resources\Orders\Pages\CreateOrder as CreateOrderPage;
use App\Modules\Orders\Filament\Resources\Orders\Pages\EditOrder as EditOrderPage;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Availability\BookingConflicts;
use App\Modules\Rental\Availability\LostDemand;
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
 * P-194 / ADR 0010 item 5 (reopened 2026-10-10): lost demand is written by a person's press, not by
 * a render. Rules: a press is a row, nothing folds; a row is written where the capacity is unknown
 * too, with the shortfall empty (not zero); rendering the form writes nothing; the numbers are what
 * was shown; nothing about the client is stored.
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

    private function press(CatalogueProduct $p, string $from, string $to, int $q = 1): void
    {
        (new LostDemand)->record($this->manager->id, $p, CarbonImmutable::parse($from), CarbonImmutable::parse($to), $q);
    }

    private function savedOrder(CatalogueProduct $p, string $from = '2030-03-02', string $to = '2030-03-03'): Order
    {
        return (new CreateOrder)($this->manager, Client::create(['name' => 'X', 'source_site' => 'prokat'])->id, null, [
            ['product_id' => $p->id, 'date_from' => $from, 'date_to' => $to, 'quantity' => 1],
        ])->order;
    }

    public function test_a_press_leaves_a_row_with_the_numbers_that_were_shown(): void
    {
        $p = $this->product();
        $this->booking($p, '2030-03-01', '2030-03-05', 2);

        $this->press($p, '2030-03-03', '2030-03-04', 1);

        $row = RentalLostDemand::sole();
        $this->assertSame(
            [$p->id, '2030-03-03', '2030-03-04', 1, 2, 2, 1, $this->manager->id],
            [$row->catalogue_product_id, $row->date_from->toDateString(), $row->date_to->toDateString(), $row->asked, $row->taken, $row->capacity, $row->shortfall, $row->actor_id],
        );
        $this->assertNotNull($row->created_at);
    }

    public function test_rendering_the_line_writes_nothing_however_often_and_even_with_a_shortfall(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);

        $line = $this->look($p, '2030-03-02', '2030-03-03', 1);
        $this->look($p, '2030-03-02', '2030-03-03', 1);

        $this->assertCount(1, $line['conflicts'], 'the collision is still shown');
        $this->assertSame(0, RentalLostDemand::count(), 'the render is not a statement that demand was lost');
    }

    public function test_opening_the_edit_page_twice_over_http_creates_no_rows_and_offers_the_button(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $order = $this->savedOrder($p);

        $url = OrderResource::getUrl('edit', ['record' => $order]);
        $first = $this->get($url)->assertOk()->assertSeeHtml('data-order-conflict')->assertSeeHtml('data-lost-demand-button')->getContent();
        $this->get($url)->assertOk();

        $this->assertStringContainsString('recordLostDemand('.$p->id.", '2030-03-02', '2030-03-03', 1)", $first);
        $this->assertStringContainsString('Записати як втрачений попит', $first);
        $this->assertSame(0, RentalLostDemand::count());
    }

    public function test_the_button_is_offered_only_beside_a_shown_collision(): void
    {
        $p = $this->product(capacity: 1);
        $order = $this->savedOrder($p);

        $this->get(OrderResource::getUrl('edit', ['record' => $order]))->assertOk()
            ->assertDontSeeHtml('data-order-conflict')->assertDontSeeHtml('data-lost-demand-button');
    }

    public function test_the_press_on_the_edit_page_writes_one_row_and_a_repeat_of_the_same_request_does_not_offer_it_again(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $order = $this->savedOrder($p);

        $page = Livewire::test(EditOrderPage::class, ['record' => $order->getKey()])
            ->assertSeeHtml('data-lost-demand-button')
            ->call('recordLostDemand', $p->id, '2030-03-02', '2030-03-03', 1);
        $this->assertSame(1, RentalLostDemand::count());
        $page->assertDontSeeHtml('data-lost-demand-button')->assertSeeHtml('data-lost-demand-done');

        $page->call('recordLostDemand', $p->id, '2030-03-02', '2030-03-03', 1);
        $this->assertSame(1, RentalLostDemand::count(), 'a double click on the same request is one row');
        $this->assertSame(1, RentalLostDemand::sole()->taken, 'the order\'s own booking is not counted as taken');
    }

    public function test_the_press_on_the_create_page_writes_the_row_and_still_saves(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);

        Livewire::test(CreateOrderPage::class)
            ->fillForm(['shared_from' => '2030-03-02', 'shared_to' => '2030-03-03', 'items' => [['product_id' => $p->id, 'quantity' => 1]]])
            ->assertSeeHtml('data-order-conflict');
        $this->assertSame(0, RentalLostDemand::count(), 'the render wrote nothing');

        Livewire::test(CreateOrderPage::class)
            ->fillForm(['shared_from' => '2030-03-02', 'shared_to' => '2030-03-03', 'items' => [['product_id' => $p->id, 'quantity' => 1]]])
            ->call('recordLostDemand', $p->id, '2030-03-02', '2030-03-03', 1);

        $this->assertSame(1, RentalLostDemand::sole()->shortfall);
    }

    public function test_two_different_requests_of_one_manager_for_one_model_in_one_hour_are_two_rows(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-31', 1);

        $this->press($p, '2030-03-02', '2030-03-03', 1);
        $this->press($p, '2030-03-10', '2030-03-12', 2);

        $this->assertSame(2, RentalLostDemand::count());
    }

    public function test_the_same_request_pressed_twice_by_the_record_is_two_rows_nothing_folds_there(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-31', 1);

        $this->press($p, '2030-03-02', '2030-03-03', 1);
        $this->press($p, '2030-03-02', '2030-03-03', 1);

        $this->assertSame(2, RentalLostDemand::count());
    }

    public function test_a_press_with_unknown_capacity_is_a_row_with_an_empty_shortfall_not_zero(): void
    {
        $p = $this->product(capacity: null);
        $this->booking($p, '2030-03-01', '2030-03-05', 5);

        $this->press($p, '2030-03-03', '2030-03-04', 5);

        $row = RentalLostDemand::sole();
        $this->assertNull($row->capacity);
        $this->assertNull($row->shortfall, 'unknown is not zero (P-107)');
        $this->assertSame(5, $row->taken);
        $this->assertSame(5, $row->asked);
    }

    public function test_a_press_with_room_left_is_still_a_row_and_its_shortfall_is_a_real_zero(): void
    {
        $p = $this->product(capacity: 10);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);

        $this->press($p, '2030-03-03', '2030-03-04', 1);

        $this->assertSame(0, RentalLostDemand::sole()->shortfall, 'known capacity, nothing short on the screen: 0, a known number');
    }

    public function test_a_request_counts_in_taken_as_the_form_showed_it(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1, BookingStatus::Request);

        $this->press($p, '2030-03-02', '2030-03-03', 1);

        $this->assertSame(1, RentalLostDemand::sole()->taken, 'context: what was shown, requests included');
    }

    public function test_the_busiest_day_counts_not_the_sum_of_bookings_that_do_not_meet(): void
    {
        $p = $this->product(capacity: 2);
        $this->booking($p, '2030-03-01', '2030-03-03', 1);
        $this->booking($p, '2030-03-04', '2030-03-06', 1);

        $this->press($p, '2030-03-02', '2030-03-05', 2);

        $row = RentalLostDemand::sole();
        $this->assertSame(1, $row->taken);
        $this->assertSame(1, $row->shortfall);
    }

    public function test_returned_and_cancelled_bookings_are_not_taken(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1, BookingStatus::Returned);
        $this->booking($p, '2030-03-01', '2030-03-05', 1, BookingStatus::Cancelled);

        $this->press($p, '2030-03-02', '2030-03-03', 1);

        $this->assertSame(0, RentalLostDemand::sole()->taken);
    }

    public function test_the_row_has_no_column_for_a_person_and_no_client_text_in_it(): void
    {
        $columns = Schema::getColumnListing('rental_lost_demand');
        foreach (['name', 'phone', 'email', 'client', 'customer', 'order_id', 'note'] as $bad) {
            foreach ($columns as $c) {
                $this->assertStringNotContainsString($bad, $c);
            }
        }
        $this->assertNotContains('outcome', $columns, 'nothing changes a row afterwards, so there is no state column');

        $client = Client::create(['name' => 'Тетяна Унікальна', 'phone' => '+380671234567', 'email' => 'secret@example.test', 'source_site' => 'prokat']);
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $this->press($p, '2030-03-02', '2030-03-03', 1);
        (new CreateOrder)($this->manager, $client->id, null, [['product_id' => $p->id, 'date_from' => '2030-07-01', 'date_to' => '2030-07-02', 'quantity' => 1]]);

        $dump = json_encode(RentalLostDemand::query()->get()->toArray(), JSON_UNESCAPED_UNICODE);
        foreach (['Тетяна', '380671234567', 'secret@example.test'] as $needle) {
            $this->assertStringNotContainsString($needle, $dump);
        }
    }

    public function test_saving_an_order_changes_no_row(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $this->press($p, '2030-03-02', '2030-03-03', 1);
        $before = RentalLostDemand::sole()->getAttributes();

        $this->savedOrder($p);

        $this->assertSame($before, RentalLostDemand::sole()->getAttributes(), 'a booking made anyway does not rewrite what the manager said');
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

    public function test_the_screen_sums_per_model_by_period_with_largest_not_sum_and_counts_unknown(): void
    {
        $a = $this->product('a', 1);
        $b = $this->product('b', 1);
        $c = $this->product('c', null);
        $this->booking($a, '2030-03-01', '2030-03-31', 1);
        $this->booking($b, '2030-03-01', '2030-03-31', 1);

        $this->press($a, '2030-03-02', '2030-03-03', 2);
        $this->press($a, '2030-03-20', '2030-03-21', 4);
        $this->press($a, '2030-03-25', '2030-03-26', 2);
        $this->press($b, '2030-03-02', '2030-03-03', 1);
        $this->press($c, '2030-03-02', '2030-03-03', 3);

        $rows = collect($this->screen()->rows())->keyBy('id');
        $this->assertSame(3, $rows[$a->id]['times']);
        $this->assertSame(4, $rows[$a->id]['shortfall'], 'a: asked 4 with 1 taken in a fleet of 1 = 4, the largest, not 2+4+2');
        $this->assertSame(1, $rows[$b->id]['times']);
        $this->assertSame(1, $rows[$b->id]['shortfall']);
        $this->assertSame(1, $rows[$c->id]['times'], 'unknown capacity is counted');
        $this->assertNull($rows[$c->id]['shortfall']);
        $this->assertSame([$a->id, $b->id, $c->id], array_column($this->screen()->rows(), 'id'), 'unknown sorts last');

        $screen = $this->screen();
        $screen->from = '2020-01-01';
        $screen->to = '2020-01-31';
        $this->assertSame([], $screen->rows(), 'the period selects');
    }

    public function test_p200_zero_and_unmeasured_read_as_not_measured_never_as_a_number_zero(): void
    {
        $room = $this->product('room', 10);
        $unknown = $this->product('unknown', null);
        $this->press($room, '2030-03-02', '2030-03-03', 1);
        $this->press($unknown, '2030-03-02', '2030-03-03', 1);

        $rows = collect($this->screen()->rows())->keyBy('id');
        $this->assertFalse($rows[$room->id]['measured']);
        $this->assertFalse($rows[$unknown->id]['measured']);

        $html = $this->get('/admin/lost-demand')->assertOk()->getContent();
        foreach ([$room, $unknown] as $p) {
            $this->assertMatchesRegularExpression('/data-lost-short="'.$p->id.'"[^>]*>\s*не виміряно\s*</u', $html);
        }
    }

    public function test_p200_the_screen_shows_both_how_many_times_and_how_many_units(): void
    {
        $a = $this->product('a', 1);
        $this->booking($a, '2030-03-01', '2030-03-31', 1);
        $this->press($a, '2030-03-02', '2030-03-03', 3);
        $this->press($a, '2030-03-10', '2030-03-11', 3);

        $html = $this->get('/admin/lost-demand')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-lost-times="'.$a->id.'"[^>]*>\s*2\s*</u', $html);
        $this->assertMatchesRegularExpression('/data-lost-short="'.$a->id.'"[^>]*>\s*3\s*</u', $html);
    }

    public function test_p200_a_claimed_but_unmeasured_model_never_stands_below_a_model_with_shortfall_one(): void
    {
        $one = $this->product('one', 1);
        $this->booking($one, '2030-03-01', '2030-03-31', 1);
        $this->press($one, '2030-03-02', '2030-03-03', 1);
        $zero = $this->product('zero', 10);
        $unknown = $this->product('unknown', null);
        for ($i = 0; $i < 3; $i++) {
            $this->press($zero, '2030-03-02', '2030-03-03', 1);
            $this->press($unknown, '2030-03-02', '2030-03-03', 1);
        }

        $ids = array_column($this->screen()->rows(), 'id');
        $this->assertSame([$zero->id, $unknown->id, $one->id], $ids, 'three claims outrank one unit; they are not at the bottom');
    }

    public function test_p200_order_is_units_then_times_then_id(): void
    {
        $big = $this->product('big', 1);
        $this->booking($big, '2030-03-01', '2030-03-31', 1);
        $this->press($big, '2030-03-02', '2030-03-03', 5);
        $many = $this->product('many', null);
        $this->press($many, '2030-03-02', '2030-03-03', 1);
        $this->press($many, '2030-03-02', '2030-03-03', 1);
        $first = $this->product('first', null);
        $this->press($first, '2030-03-02', '2030-03-03', 1);
        $second = $this->product('second', null);
        $this->press($second, '2030-03-02', '2030-03-03', 1);

        $this->assertSame([$big->id, $many->id, $first->id, $second->id], array_column($this->screen()->rows(), 'id'));
    }

    public function test_the_screen_opens_over_http_for_full_access_and_not_for_staff(): void
    {
        $p = $this->product(capacity: 1);
        $this->booking($p, '2030-03-01', '2030-03-05', 1);
        $this->press($p, '2030-03-02', '2030-03-03', 1);
        $u = $this->product('u', null);
        $this->press($u, '2030-03-02', '2030-03-03', 1);

        $this->get('/admin/lost-demand')->assertOk()->assertSee('Чого не вистачало')->assertSee('Намет tent')->assertSeeHtml('data-lost-short="'.$p->id.'"')
            ->assertSee('невідомо');

        $this->actingAs(User::factory()->staff()->create());
        $this->get('/admin/lost-demand')->assertForbidden();
        $this->assertFalse(LostDemandScreen::canAccess());
    }
}
