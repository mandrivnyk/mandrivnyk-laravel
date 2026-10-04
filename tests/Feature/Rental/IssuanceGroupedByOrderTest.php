<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Filament\OrderCardPresenter;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\OrderStatusLabel;
use App\Modules\Orders\Numbering\OrderNumber;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Filament\Resources\Bookings\BookingIssuanceResource;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Labels\BookingStatusLabel;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Providers\Filament\AdminPanelProvider;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesRealOrder;
use Tests\TestCase;

/**
 * P-104: the issuance screen has a row per order, positions inside; the words of
 * a status are the order's words; dates read day first.
 */
class IssuanceGroupedByOrderTest extends TestCase
{
    use CreatesRealOrder;
    use RefreshDatabase;

    /** Measured 2026-10-04 on the screen before P-104, 13 + 2 + 1 positions in three orders. */
    private const QUERIES_BEFORE = 6;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        App::setLocale('uk');
        $this->location = Location::create(['code' => 'main', 'name' => 'Магазин', 'role' => LocationRole::Customer, 'address' => 'Kyiv', 'is_active' => true]);
        $this->actingAs(User::factory()->fullAccess()->create());
    }

    private function position(int $orderId, string $from = '2026-10-05', string $to = '2026-10-07', BookingStatus $status = BookingStatus::Issued): RentalBooking
    {
        static $n = 0;
        $product = CatalogueProduct::create(['slug' => 'g-'.++$n, 'max_quantity' => 5, 'servicing_days' => 1]);

        return RentalBooking::create([
            'order_id' => $orderId, 'catalogue_product_id' => $product->id, 'quantity' => 1,
            'date_from' => $from, 'date_to' => $to, 'billed_days' => 1, 'is_weekend' => false,
            'unit_price' => 1, 'total_price' => 1, 'status' => $status, 'channel' => 'site',
            'pickup_location_id' => $this->location->id, 'return_location_id' => $this->location->id,
        ]);
    }

    private function page(string $status = 'issued')
    {
        return Livewire::test(ListBookingIssuance::class)->filterTable('status', $status);
    }

    public function test_an_order_of_thirteen_positions_is_one_group_with_all_thirteen_inside(): void
    {
        $order = $this->realOrderId();
        $ids = collect(range(1, 13))->map(fn () => $this->position($order)->id);
        $other = $this->position($this->realOrderId(), '2026-11-01', '2026-11-02');
        DB::table('orders')->where('id', $order)->update(['number' => 1002044]);

        $page = $this->page();
        $groups = $page->instance()->getTable()->getGroups();
        $this->assertCount(1, $groups, 'one way to group, and it is the order');

        $html = $page->assertCanSeeTableRecords($ids->all())->assertCanSeeTableRecords([$other->id])->html();
        $this->assertStringContainsString(OrderNumber::format(1002044).' · 5 жов 2026 – 7 жов 2026 · позицій у замовленні: 13', strip_tags($html), 'thirteen positions under one header');
        $this->assertStringContainsString('позицій у замовленні: 1', strip_tags($html));
        $this->assertSame(2, substr_count($html, 'x-on:click="toggleCollapseGroup('), 'fourteen positions, two orders, two headers');
    }

    public function test_the_group_states_the_shared_period_once_and_a_position_with_another_period_shows_its_own(): void
    {
        $order = $this->realOrderId();
        $same = $this->position($order, '2026-10-05', '2026-10-07');
        $differs = $this->position($order, '2026-10-06', '2026-10-09');
        $this->position($order, '2026-10-05', '2026-10-09');

        $page = $this->page();
        $html = $page->html();
        $this->assertStringContainsString('5 жов 2026 – 9 жов 2026', strip_tags($html), 'the group covers the whole span');

        $rows = $page->instance()->getTableRecords()->keyBy('id');
        $this->assertTrue(BookingIssuanceResource::hasOwnPeriod($rows[$differs->id]) && BookingIssuanceResource::hasOwnPeriod($rows[$same->id]), 'when periods differ no position may lean on the header');

        $page->assertSeeText('7 жов 2026')->assertSeeText('9 жов 2026');
    }

    public function test_when_the_period_is_shared_the_positions_do_not_repeat_it(): void
    {
        $order = $this->realOrderId();
        $a = $this->position($order);
        $this->position($order);
        $rows = $this->page()->instance()->getTableRecords();

        $this->assertCount(2, $rows);
        $this->assertSame([false, false], $rows->map(fn ($r) => BookingIssuanceResource::hasOwnPeriod($r))->all());
        $this->assertStringContainsString('5 жов 2026 – 7 жов 2026', BookingIssuanceResource::groupTitle($rows->firstWhere('id', $a->id)));
    }

    public function test_the_group_holds_together_under_any_sort(): void
    {
        $o1 = $this->realOrderId();
        $o2 = $this->realOrderId();
        $this->position($o1, '2026-10-01', '2026-10-02');
        $this->position($o2, '2026-10-03', '2026-10-04');
        $this->position($o1, '2026-10-10', '2026-10-11');
        $this->position($o2, '2026-10-05', '2026-10-06');

        foreach (['date_from', 'date_to', 'id'] as $column) {
            foreach (['asc', 'desc'] as $direction) {
                $orders = $this->page()->sortTable($column, $direction)->instance()->getTableRecords()->pluck('order_id')->all();
                $this->assertSame(array_values(array_unique($orders)), $this->collapse($orders), "{$column} {$direction}: the order must not fall apart");
            }
        }
    }

    /** Consecutive runs collapsed to one, so a split order shows up as a repeat. */
    private function collapse(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            if (end($out) !== $v) {
                $out[] = $v;
            }
        }

        return $out;
    }

    public function test_booking_statuses_read_exactly_as_the_order_card_reads_them(): void
    {
        foreach (BookingStatus::cases() as $status) {
            $rung = OrderStatus::tryFrom($status->value);
            if ($rung === null) {
                continue;
            }
            $this->assertSame(OrderCardPresenter::statusLabel($rung), BookingStatusLabel::label($status), $status->value);
            $this->assertNotSame($status->value, BookingStatusLabel::label($status), 'a word, not the machine value');
        }
        $this->assertSame(['cancelled'], collect(BookingStatus::cases())->filter(fn ($s) => OrderStatus::tryFrom($s->value) === null)->map->value->values()->all());
        $this->assertSame('Скасовано', BookingStatusLabel::label(BookingStatus::Cancelled));
    }

    public function test_the_screen_and_the_order_card_say_the_same_word_for_every_shared_status_and_follow_a_rename(): void
    {
        foreach (['request', 'verbal', 'paid', 'issued', 'returned'] as $code) {
            OrderStatusLabel::where('code', $code)->sole()->update(['name_uk' => "Перейменовано {$code}"]);
        }

        foreach (BookingStatus::cases() as $status) {
            if ($status === BookingStatus::Cancelled) {
                continue;
            }
            $orderId = DB::table('orders')->insertGetId([
                'site' => 'prokat', 'customer_id' => $this->realClientId(), 'status' => $status->value, 'channel' => 'site',
                'currency' => 'UAH', 'total_amount' => 1, 'discount_amount' => 0, 'shipping_amount' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $booking = $this->position($orderId, status: $status);

            $word = "Перейменовано {$status->value}";
            $card = $this->get(OrderResource::getUrl('view', ['record' => $orderId]))->assertOk()->getContent();
            $this->assertStringContainsString($word, strip_tags($card), "{$status->value}: the card");
            $this->page($status->value)->assertTableColumnFormattedStateSet('status', $word, record: $booking);
        }

    }

    public function test_cancelled_has_its_own_fixed_words_and_both_languages(): void
    {
        $order = $this->realOrderId();
        $this->position($order, status: BookingStatus::Cancelled);
        $this->page('cancelled')->assertSeeText('Скасовано');

        App::setLocale('ru');
        $this->assertSame('Отменено', BookingStatusLabel::label(BookingStatus::Cancelled));
    }

    public function test_the_filter_offers_the_same_captions(): void
    {
        $options = BookingStatusLabel::options();
        $this->assertSame(array_map(fn ($s) => $s->value, BookingStatus::cases()), array_keys($options));
        OrderStatusLabel::where('code', 'returned')->sole()->update(['name_uk' => 'Повернули']);
        $this->assertSame('Повернули', BookingStatusLabel::options()['returned']);
    }

    public function test_dates_read_day_first(): void
    {
        $this->assertSame('j M Y', AdminPanelProvider::DATE_FORMAT);
        $this->assertSame('23 вер 2026', Carbon::parse('2026-09-23')->locale('uk')->translatedFormat(AdminPanelProvider::DATE_FORMAT));
        $this->assertSame('23 вер 2026', BookingIssuanceResource::formatDate('2026-09-23'));

        $order = $this->realOrderId();
        $this->position($order, '2026-09-23', '2026-09-25');
        $text = strip_tags($this->page()->html());
        $this->assertStringContainsString('23 вер 2026 – 25 вер 2026', $text);
        $this->assertStringNotContainsString('вер 23, 2026', $text);
    }

    public function test_the_table_default_is_ours_not_filaments(): void
    {
        $table = Livewire::test(ListBookingIssuance::class)->instance()->getTable();
        $this->assertSame(AdminPanelProvider::DATE_FORMAT, $table->getDefaultDateDisplayFormat());
        $this->assertSame(AdminPanelProvider::DATE_TIME_FORMAT, $table->getDefaultDateTimeDisplayFormat());
    }

    public function test_a_filter_that_hides_positions_makes_the_header_say_both_numbers(): void
    {
        $order = $this->realOrderId();
        foreach (range(1, 3) as $_) {
            $this->position($order);
        }
        foreach (range(1, 10) as $_) {
            $this->position($order, status: BookingStatus::Paid);
        }

        $text = strip_tags($this->page()->html());
        $this->assertStringContainsString('позицій у замовленні: 13, показано: 3', $text);

        $text = strip_tags($this->page('paid')->html());
        $this->assertStringContainsString('позицій у замовленні: 13, показано: 10', $text);
    }

    public function test_a_filter_that_hides_nothing_leaves_the_header_with_one_number(): void
    {
        $order = $this->realOrderId();
        foreach (range(1, 3) as $_) {
            $this->position($order);
        }

        $text = strip_tags($this->page()->html());
        $this->assertStringContainsString('позицій у замовленні: 3', $text);
        $this->assertStringNotContainsString('показано', $text);

        $text = strip_tags($this->page()->removeTableFilter('status')->html());
        $this->assertStringContainsString('позицій у замовленні: 3', $text);
        $this->assertStringNotContainsString('показано', $text);
    }

    public function test_the_screen_costs_no_more_queries_than_before_grouping(): void
    {
        foreach ([13, 2, 1] as $positions) {
            $order = $this->realOrderId();
            foreach (range(1, $positions) as $_) {
                $this->position($order);
            }
        }

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        Livewire::test(ListBookingIssuance::class);

        $this->assertLessThanOrEqual(self::QUERIES_BEFORE, $queries, "queries: {$queries}");
    }
}
