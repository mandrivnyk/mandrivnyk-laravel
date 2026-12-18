<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Actions\EditOrder;
use App\Modules\Orders\Actions\OrderEditRefused;
use App\Modules\Orders\Filament\Resources\Orders\OrderResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Actions\AnswerReplacement;
use App\Modules\Rental\Actions\CancelBooking;
use App\Modules\Rental\Actions\IssueUnit;
use App\Modules\Rental\Actions\OfferReplacement;
use App\Modules\Rental\Actions\PinUnit;
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Enums\OfferAnswer;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Exceptions\ReplacementRefused;
use App\Modules\Rental\Filament\Resources\Bookings\Pages\ListBookingIssuance;
use App\Modules\Rental\Fleet\UnitAvailability;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Pricing\PriceCalculator;
use App\Modules\Rental\Pricing\Tariff;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\AssertsNotificationBody;
use Tests\TestCase;

/**
 * P-187: the client accepted other gear, and the booking becomes a booking of it. The same row, money
 * recounted by today's rules, old pins let go, and no cancellation, return or second issue invented.
 */
class ReplaceBookedGearTest extends TestCase
{
    use AssertsNotificationBody;
    use RefreshDatabase;

    private const OLD_TIERS = [1 => 500.40, 2 => 900.60, 3 => 1250.60, 4 => 1500, 5 => 1700];

    private const NEW_TIERS = [1 => 800, 2 => 1500, 3 => 2100, 4 => 2600, 5 => 3000];

    private User $manager;

    private Location $location;

    private CatalogueProduct $tent;

    private CatalogueProduct $big;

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
        $this->tent = $this->product('tent', 'Намет 2', self::OLD_TIERS, usedPrice: 3000);
        $this->big = $this->product('big-tent', 'Намет 4', self::NEW_TIERS, usedPrice: 5000);
    }

    protected function tearDown(): void
    {
        try {
            CarbonImmutable::setTestNow();
        } finally {
            parent::tearDown();
        }
    }

    private function product(string $slug, string $name, array $tiers, ?float $usedPrice, bool $rentable = true, bool $tariff = true): CatalogueProduct
    {
        $p = CatalogueProduct::create(['slug' => $slug, 'is_rentable' => $rentable, 'servicing_days' => 1, 'tracks_units' => true]);
        CatalogueProductTranslation::create(['catalogue_product_id' => $p->id, 'locale' => 'uk', 'name' => $name]);
        if ($tariff) {
            $t = RentalTariff::create(['catalogue_product_id' => $p->id, 'currency' => 'UAH', 'price_next' => 150, 'tier_count' => 5, 'weekend_mode' => null]);
            foreach ($tiers as $day => $price) {
                $t->tiers()->create(['day' => $day, 'price' => $price]);
            }
        }
        if ($usedPrice !== null) {
            CatalogueProductVariant::create(['catalogue_product_id' => $p->id, 'condition' => VariantCondition::Used, 'price' => $usedPrice, 'is_available' => true, 'sort' => 1]);
        }

        return $p;
    }

    private function calc(array $tiers, int $days, int $qty = 1): float
    {
        return (new PriceCalculator)->total(new Tariff($tiers, tierCount: 5, priceNext: 150), $days, $qty);
    }

    private function unit(string $no, ?CatalogueProduct $p = null): FleetUnit
    {
        return FleetUnit::create([
            'catalogue_product_id' => ($p ?? $this->tent)->id, 'inventory_no' => $no,
            'current_location_id' => $this->location->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => '2024-05-01',
        ]);
    }

    private function booking(string $from = '2030-02-10', string $to = '2030-02-13', int $qty = 1): RentalBooking
    {
        $client = DB::table('clients')->insertGetId(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat', 'created_at' => now(), 'updated_at' => now()]);
        $order = (new CreateOrder)($this->manager, $client, null, [
            ['product_id' => $this->tent->id, 'date_from' => $from, 'date_to' => $to, 'quantity' => $qty],
        ])->order;

        return RentalBooking::where('order_id', $order->id)->sole();
    }

    private function accept(RentalBooking $booking, ?CatalogueProduct $to = null, $newDate = null)
    {
        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет на 4 особи');

        return app(AnswerReplacement::class)($offer, OfferAnswer::Accepted, $this->manager, $to ?? $this->big, $newDate === null ? null : CarbonImmutable::parse($newDate));
    }

    public function test_the_model_of_the_same_booking_changes_and_its_history_stays_one(): void
    {
        $booking = $this->booking();
        $item = DB::table('order_items')->where('rental_booking_id', $booking->id)->sole();

        $this->accept($booking);

        $fresh = $booking->fresh();
        $this->assertSame($this->big->id, $fresh->catalogue_product_id);
        $this->assertSame(1, RentalBooking::count(), 'no second booking');
        $this->assertSame($booking->id, DB::table('order_items')->where('id', $item->id)->value('rental_booking_id'));
        $this->assertSame($this->big->id, DB::table('order_items')->where('id', $item->id)->value('catalogue_product_id'));
        $this->assertSame('Намет 4', DB::table('order_items')->where('id', $item->id)->value('name_snapshot'));
        $this->assertSame(BookingStatus::Request, $fresh->status);
        $this->assertSame('accepted', DB::table('rental_booking_offers')->sole()->answer);
    }

    public function test_price_and_tariff_are_those_of_the_new_model(): void
    {
        $booking = $this->booking(qty: 2);
        $this->assertEqualsWithDelta($this->calc(self::OLD_TIERS, 3, 2), (float) $booking->total_price, 0.001);

        $this->accept($booking);

        $fresh = $booking->fresh();
        $this->assertEqualsWithDelta($this->calc(self::NEW_TIERS, 3, 2), (float) $fresh->total_price, 0.001, 'the new tariff, not the old sum');
        $this->assertEqualsWithDelta(2100.0, (float) $fresh->unit_price, 0.001);
        $this->assertSame(3, $fresh->billed_days);
        $this->assertNotEquals((float) $booking->total_price, (float) $fresh->total_price);
        $this->assertEqualsWithDelta($this->calc(self::NEW_TIERS, 3, 2), (float) DB::table('order_items')->where('rental_booking_id', $booking->id)->value('total_price'), 0.001);
    }

    public function test_a_cheaper_model_makes_the_booking_cheaper_and_the_order_total_follows_by_the_difference(): void
    {
        $cheap = $this->product('mat', 'Килимок', [1 => 100, 2 => 150, 3 => 200, 4 => 250, 5 => 300], usedPrice: 400);
        $booking = $this->booking();
        $orderId = $booking->order_id;
        DB::table('orders')->where('id', $orderId)->update(['total_amount' => DB::raw('total_amount + 70')]);
        $before = (float) DB::table('orders')->where('id', $orderId)->value('total_amount');

        $this->accept($booking, $cheap);

        $this->assertEqualsWithDelta(200.0, (float) $booking->fresh()->total_price, 0.001);
        $this->assertEqualsWithDelta($before - (float) $booking->total_price + 200.0, (float) DB::table('orders')->where('id', $orderId)->value('total_amount'), 0.001, 'moved by the difference, the extra 70 stays');
    }

    /** P-199: a real discount on the order, put there the way a manager does (EditOrder, lines untouched). */
    private function discount(RentalBooking $booking, string $amount): void
    {
        $item = OrderItem::where('rental_booking_id', $booking->id)->sole();
        (new EditOrder)($this->manager, Order::find($booking->order_id), [[
            'item_id' => $item->id, 'product_id' => $booking->catalogue_product_id,
            'date_from' => $booking->date_from->toDateString(), 'date_to' => $booking->date_to->toDateString(), 'quantity' => $booking->quantity,
        ]], null, null, $amount, 'student');
    }

    public function test_a_real_discount_stays_off_the_total_after_a_replacement(): void
    {
        $cheap = $this->product('mat', 'Килимок', [1 => 100, 2 => 150, 3 => 200, 4 => 250, 5 => 300], usedPrice: 400);
        $booking = $this->booking();
        $this->discount($booking, '100');
        $orderId = $booking->order_id;
        $this->assertEqualsWithDelta($this->calc(self::OLD_TIERS, 3) - 100, (float) DB::table('orders')->where('id', $orderId)->value('total_amount'), 0.001);

        $this->accept($booking, $cheap);

        $this->assertEqualsWithDelta(200.0 - 100, (float) DB::table('orders')->where('id', $orderId)->value('total_amount'), 0.001, 'new items less the same discount (P-199)');
        $this->assertSame('100.0000', DB::table('orders')->where('id', $orderId)->value('discount_amount'));
    }

    public function test_the_deposit_is_the_rule_of_the_new_model_not_the_old_figure(): void
    {
        $booking = $this->booking(qty: 2);
        $this->assertEqualsWithDelta(6000.0, (float) $booking->deposit_amount, 0.001);

        $this->accept($booking);

        $this->assertEqualsWithDelta(10000.0, (float) $booking->fresh()->deposit_amount, 0.001, 'used variant of the new model times quantity');
    }

    public function test_a_new_model_with_no_priced_variant_leaves_the_deposit_unknown_not_the_old_one(): void
    {
        $bare = $this->product('bare', 'Без ціни б/в', self::NEW_TIERS, usedPrice: null);
        $booking = $this->booking();

        $this->accept($booking, $bare);

        $this->assertNull($booking->fresh()->deposit_amount);
    }

    public function test_the_pinned_unit_of_the_old_model_is_let_go_with_an_event_of_the_unit(): void
    {
        $booking = $this->booking();
        $unit = $this->unit('T-1');
        app(PinUnit::class)($booking, $unit, $this->manager);
        $this->assertSame(1, DB::table('occupancies')->where('booking_id', $booking->id)->count());

        $this->accept($booking);

        $this->assertSame(0, DB::table('occupancies')->where('booking_id', $booking->id)->count());
        $events = DB::table('fleet_unit_events')->where('fleet_unit_id', $unit->id)->orderBy('id')->get();
        $this->assertSame(['pinned', 'unpinned'], $events->pluck('type')->all());
        $this->assertSame($this->manager->id, $events->last()->actor_id);
        $free = app(UnitAvailability::class)->freeFor($this->tent->id, CarbonImmutable::parse('2030-02-10'), CarbonImmutable::parse('2030-02-13'));
        $this->assertTrue($free->contains('id', $unit->id), 'the unit is free for other bookings again');
    }

    public function test_nothing_is_cancelled_returned_or_issued_a_second_time(): void
    {
        $booking = $this->booking();
        $unit = $this->unit('T-1');
        app(PinUnit::class)($booking, $unit, $this->manager);
        $bookingEventsBefore = DB::table('rental_booking_events')->where('booking_id', $booking->id)->count();

        $this->accept($booking);

        $fresh = $booking->fresh();
        $this->assertNotSame(BookingStatus::Cancelled, $fresh->status);
        $this->assertNull($fresh->cancellation_kind);
        $this->assertSame(0, DB::table('rental_booking_refunds')->count());
        $this->assertSame(['pinned', 'unpinned'], DB::table('fleet_unit_events')->orderBy('id')->pluck('type')->all(), 'no issued, no received, no inspected');
        $events = DB::table('rental_booking_events')->where('booking_id', $booking->id)->orderBy('id')->get();
        $this->assertCount($bookingEventsBefore + 1, $events);
        $this->assertSame($events->last()->from_status, $events->last()->to_status, 'the status did not move');
        $this->assertNotContains('cancelled', $events->pluck('to_status')->all());
        $this->assertNotContains('issued', $events->pluck('to_status')->all());
        $this->assertSame(0, DB::table('order_events')->where('type', 'booking_cancel')->count());
        $this->assertSame(0, DB::table('order_events')->where('type', 'offer_declined')->count());
    }

    public function test_the_change_leaves_events_with_the_actor_on_the_booking_and_the_order(): void
    {
        $booking = $this->booking();

        $this->accept($booking);

        $event = DB::table('rental_booking_events')->where('booking_id', $booking->id)->orderByDesc('id')->first();
        $this->assertSame($this->manager->id, $event->actor_id);
        foreach (['Намет 2', 'Намет 4', 'Форсмажор'] as $text) {
            $this->assertStringContainsString($text, $event->note);
        }
        $order = DB::table('order_events')->where('type', 'offer_accepted')->sole();
        $this->assertSame($this->manager->id, $order->actor_id);
        foreach (['Намет 2', 'Намет 4', 'Форсмажор', 'застава'] as $text) {
            $this->assertStringContainsString($text, $order->note);
        }
    }

    public function test_a_new_date_moves_the_end_and_is_priced_for_the_new_model(): void
    {
        $booking = $this->booking();

        $this->accept($booking, null, '2030-02-15');

        $fresh = $booking->fresh();
        $this->assertSame('2030-02-15', $fresh->date_to->toDateString());
        $this->assertSame(5, $fresh->billed_days);
        $this->assertEqualsWithDelta(3000.0, (float) $fresh->total_price, 0.001);
    }

    public function test_a_unit_already_out_refuses_the_whole_answer(): void
    {
        $booking = $this->booking();
        $unit = $this->unit('T-1');
        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет');
        app(IssueUnit::class)($booking, $unit, $this->manager);
        $booking->update(['status' => BookingStatus::Paid]);

        try {
            app(AnswerReplacement::class)($offer, OfferAnswer::Accepted, $this->manager, $this->big);
            $this->fail('replaced a booking whose unit is out');
        } catch (ReplacementRefused) {
        }

        $this->assertNull(DB::table('rental_booking_offers')->sole()->answer);
        $this->assertSame($this->tent->id, $booking->fresh()->catalogue_product_id);
        $this->assertSame(0, DB::table('order_events')->where('type', 'offer_accepted')->count());
        $this->assertSame(1, DB::table('occupancies')->where('booking_id', $booking->id)->whereNotNull('actual_from')->count());
    }

    public function test_a_model_that_cannot_be_priced_or_rented_refuses_and_leaves_everything(): void
    {
        $noTariff = $this->product('notariff', 'Без тарифу', [], usedPrice: 100, tariff: false);
        $closed = $this->product('closed', 'Не здається', self::NEW_TIERS, usedPrice: 100, rentable: false);
        $booking = $this->booking();
        $unit = $this->unit('T-1');
        app(PinUnit::class)($booking, $unit, $this->manager);
        $before = DB::table('rental_bookings')->where('id', $booking->id)->first();

        foreach ([$noTariff, $closed, $this->tent] as $bad) {
            $offer = app(OfferReplacement::class)($booking, $this->manager, 'Щось');
            try {
                app(AnswerReplacement::class)($offer, OfferAnswer::Accepted, $this->manager, $bad);
                $this->fail("replaced with {$bad->slug}");
            } catch (ReplacementRefused) {
            }
            $this->assertNull($offer->fresh()->answer, 'the offer stays open');
            DB::table('rental_booking_offers')->delete();
        }

        $this->assertEquals($before, DB::table('rental_bookings')->where('id', $booking->id)->first());
        $this->assertSame(1, DB::table('occupancies')->where('booking_id', $booking->id)->count(), 'the pin was not let go by a refused replacement');
        $this->assertSame(['pinned'], DB::table('fleet_unit_events')->pluck('type')->all());
    }

    /** P-197: P-187 lets the new end move both ways; this refusal alone tells "moved back" from "swapped places". */
    public function test_an_end_earlier_than_the_start_refuses_by_name_and_leaves_everything(): void
    {
        $booking = $this->booking('2030-02-10', '2030-02-13');
        $before = DB::table('rental_bookings')->where('id', $booking->id)->first();
        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет');

        try {
            app(AnswerReplacement::class)($offer, OfferAnswer::Accepted, $this->manager, $this->big, CarbonImmutable::parse('2030-02-09'));
            $this->fail('replaced with an end before the start');
        } catch (ReplacementRefused $e) {
            $this->assertSame('Нова дата повернення 2030-02-09 раніше за початок прокату 2030-02-10.', $e->getMessage());
        }

        $this->assertNull($offer->fresh()->answer, 'the offer stays open');
        $this->assertEquals($before, DB::table('rental_bookings')->where('id', $booking->id)->first());
        $this->assertSame(0, DB::table('order_events')->where('type', 'offer_accepted')->count());
    }

    public function test_the_end_on_the_start_day_and_an_end_moved_back_are_not_refused(): void
    {
        $this->accept($this->booking('2030-02-10', '2030-02-13'), null, '2030-02-10');
        $this->assertSame('2030-02-10', RentalBooking::query()->sole()->date_to->toDateString());

        $other = $this->booking('2030-03-10', '2030-03-15');
        $this->accept($other, null, '2030-03-12');
        $this->assertSame('2030-03-12', $other->fresh()->date_to->toDateString());
    }

    /** P-197: a booking without a model (the column is nullable) is refused by name, not by a failed lookup. */
    public function test_a_booking_without_a_model_refuses_by_name_and_leaves_everything(): void
    {
        $booking = $this->booking();
        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет');
        DB::table('rental_bookings')->where('id', $booking->id)->update(['catalogue_product_id' => null]);
        $before = DB::table('rental_bookings')->where('id', $booking->id)->first();

        try {
            app(AnswerReplacement::class)($offer, OfferAnswer::Accepted, $this->manager, $this->big);
            $this->fail('replaced a booking without a model');
        } catch (ReplacementRefused $e) {
            $this->assertSame('Бронь без товару не переводиться на інший.', $e->getMessage());
        }

        $this->assertNull($offer->fresh()->answer);
        $this->assertEquals($before, DB::table('rental_bookings')->where('id', $booking->id)->first());
    }

    public function test_the_answer_without_a_model_still_records_only_the_answer(): void
    {
        $booking = $this->booking();
        $before = DB::table('rental_bookings')->where('id', $booking->id)->first();
        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет');

        app(AnswerReplacement::class)($offer, OfferAnswer::Accepted, $this->manager);

        $this->assertEquals($before, DB::table('rental_bookings')->where('id', $booking->id)->first());
    }

    public function test_a_deposit_is_still_refused_after_the_replacement_until_the_first_issue(): void
    {
        $booking = $this->booking();
        $this->accept($booking);

        $this->expectException(DepositRefused::class);
        app(TakeDeposit::class)(Order::findOrFail($booking->order_id), DepositKind::Cash, $this->manager, 1000);
    }

    public function test_the_replaced_booking_issues_with_a_unit_of_the_new_model_only(): void
    {
        $booking = $this->booking();
        $this->accept($booking);

        try {
            app(IssueUnit::class)($booking->fresh(), $this->unit('OLD-1'), $this->manager);
            $this->fail('a unit of the old model was issued');
        } catch (\InvalidArgumentException) {
        }
        app(IssueUnit::class)($booking->fresh(), $this->unit('NEW-1', $this->big), $this->manager);
        $this->assertSame(BookingStatus::Issued, $booking->fresh()->status);
    }

    // ---- cancellation without a replacement is visible on the order -----------------------

    public function test_a_plain_cancellation_leaves_an_event_on_the_order_with_kind_and_reason(): void
    {
        $booking = $this->booking();

        app(CancelBooking::class)($booking, $this->manager, CancellationKind::Client, 'Передумав їхати');

        $event = DB::table('order_events')->where('type', 'booking_cancel')->sole();
        $this->assertSame($booking->order_id, $event->order_id);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertStringContainsString('Клієнт відмовився', $event->note);
        $this->assertStringContainsString('Передумав їхати', $event->note);
        $this->assertStringContainsString("#{$booking->id}", $event->note);
    }

    public function test_a_repeated_cancellation_writes_no_second_order_event(): void
    {
        $booking = $this->booking();
        app(CancelBooking::class)($booking, $this->manager, CancellationKind::Client, 'раз');
        app(CancelBooking::class)($booking, $this->manager, CancellationKind::Client, 'два');

        $this->assertSame(1, DB::table('order_events')->where('type', 'booking_cancel')->count());
    }

    public function test_a_declined_offer_still_writes_its_own_single_order_event(): void
    {
        $booking = $this->booking();
        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет');

        app(AnswerReplacement::class)($offer, OfferAnswer::Declined, $this->manager);

        $this->assertSame(1, DB::table('order_events')->where('type', 'offer_declined')->count());
        $this->assertSame(0, DB::table('order_events')->where('type', 'booking_cancel')->count());
    }

    public function test_the_order_card_over_http_shows_the_cancellation_and_the_replacement(): void
    {
        $cancelled = $this->booking();
        app(CancelBooking::class)($cancelled, $this->manager, CancellationKind::ForceMajeure, 'Намет згорів');
        $replaced = $this->booking();
        $this->accept($replaced);

        $this->get(OrderResource::getUrl('view', ['record' => $cancelled->order_id]))->assertOk()
            ->assertSee('Бронь скасовано')->assertSee('Форсмажор: не змогли видати')->assertSee('Намет згорів');
        $this->get(OrderResource::getUrl('view', ['record' => $replaced->order_id]))->assertOk()
            ->assertSee('Клієнт погодився на заміну')->assertSee('переведено на');
    }

    // ---- the screen -----------------------------------------------------------------------

    public function test_the_screen_asks_for_the_model_on_agreement_and_changes_the_booking(): void
    {
        $booking = $this->booking();
        $unit = $this->unit('T-1');
        app(PinUnit::class)($booking, $unit, $this->manager);
        app(OfferReplacement::class)($booking, $this->manager, 'Намет на 4 особи');
        $page = fn () => Livewire::test(ListBookingIssuance::class)->filterTable('status', 'request');

        $page()->callAction(TestAction::make('answer')->table($booking), ['answer' => 'accepted'])->assertHasActionErrors(['replacement_id' => 'required']);
        $this->assertSame($this->tent->id, $booking->fresh()->catalogue_product_id);

        $page()->callAction(TestAction::make('answer')->table($booking), ['answer' => 'accepted', 'replacement_id' => $this->big->id])->assertHasNoActionErrors();

        $this->assertSame($this->big->id, $booking->fresh()->catalogue_product_id);
        $this->assertSame(0, DB::table('occupancies')->where('booking_id', $booking->id)->count());
    }

    public function test_the_screen_says_why_when_the_unit_is_out_and_changes_nothing(): void
    {
        $booking = $this->booking();
        $offer = app(OfferReplacement::class)($booking, $this->manager, 'Намет');
        app(IssueUnit::class)($booking, $this->unit('T-1'), $this->manager);
        $booking->update(['status' => BookingStatus::Paid]);

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid')
            ->callAction(TestAction::make('answer')->table($booking), ['answer' => 'accepted', 'replacement_id' => $this->big->id])
            ->assertNotified('Не записано');

        $this->assertSame($this->tent->id, $booking->fresh()->catalogue_product_id);
        $this->assertNull($offer->fresh()->answer);
    }

    public function test_the_issuance_page_opens_over_http_with_an_open_offer(): void
    {
        $booking = $this->booking();
        app(OfferReplacement::class)($booking, $this->manager, 'Намет');

        $this->get('/admin/booking-issuance?filters[status][value]=request')->assertOk()->assertSee('Відповідь клієнта');
    }

    /** P-205: a hundred percent discount (P-204 allows it) leaves the total at 0; a cheaper model must not take it below. */
    public function test_a_cheaper_model_cannot_take_a_fully_discounted_total_below_zero(): void
    {
        $cheap = $this->product('mat', 'Килимок', [1 => 100, 2 => 150, 3 => 200, 4 => 250, 5 => 300], usedPrice: 400);
        $booking = $this->booking();
        $this->discount($booking, '1250.60');
        $orderId = $booking->order_id;
        $this->assertSame('0.0000', DB::table('orders')->where('id', $orderId)->value('total_amount'), 'a hundred percent is allowed and leaves nothing to pay');
        $events = DB::table('rental_booking_price_changes')->count();

        try {
            $this->accept($booking, $cheap);
            $this->fail('the replacement went through; the order total became '.DB::table('orders')->where('id', $orderId)->value('total_amount'));
        } catch (OrderEditRefused $e) {
            $this->assertSame(
                'Заміна товару в броні: замовлення не може коштувати менше за нуль. Сума була б -1050.6 грн (було 0 грн). Нічого не змінено; зменште знижку, а тоді міняйте.',
                $e->getMessage(),
            );
        }

        $this->assertSame('0.0000', DB::table('orders')->where('id', $orderId)->value('total_amount'));
        $this->assertSame($this->tent->id, $booking->fresh()->catalogue_product_id, 'refused whole');
        $this->assertSame($events, DB::table('rental_booking_price_changes')->count());
    }

    /** P-205: zero stays allowed, also on the way through a replacement. */
    public function test_a_replacement_that_lands_the_total_exactly_on_zero_goes_through(): void
    {
        $cheap = $this->product('mat', 'Килимок', [1 => 100, 2 => 150, 3 => 200, 4 => 250, 5 => 300], usedPrice: 400);
        $booking = $this->booking();
        $this->discount($booking, '200');
        $orderId = $booking->order_id;

        $this->accept($booking, $cheap);

        $this->assertSame('0.0000', DB::table('orders')->where('id', $orderId)->value('total_amount'));
        $this->assertSame($cheap->id, $booking->fresh()->catalogue_product_id);
    }

    public function test_the_screen_shows_the_manager_the_refusal_of_a_negative_total(): void
    {
        $cheap = $this->product('mat', 'Килимок', [1 => 100, 2 => 150, 3 => 200, 4 => 250, 5 => 300], usedPrice: 400);
        $booking = $this->booking();
        $this->discount($booking, '1250.60');
        app(OfferReplacement::class)($booking, $this->manager, 'Килимок');

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'request')
            ->callAction(TestAction::make('answer')->table($booking), ['answer' => 'accepted', 'replacement_id' => $cheap->id])
            ->assertNotified('Не записано');

        $this->assertSame($this->tent->id, $booking->fresh()->catalogue_product_id);
    }

    /**
     * P-211 (the follow-up P-197 left): four of the six refusals were caught by class only, so one reason could
     * stand in for another. Each is told apart here by the words the person reads.
     */
    public function test_each_refusal_of_a_replacement_says_its_own_reason(): void
    {
        $say = function (RentalBooking $booking, ?CatalogueProduct $to, bool $issueFirst = false) {
            $offer = app(OfferReplacement::class)($booking, $this->manager, 'Щось');
            if ($issueFirst) {
                app(IssueUnit::class)($booking, $this->unit('T-1'), $this->manager);
                $booking->update(['status' => BookingStatus::Paid]);
            }
            try {
                app(AnswerReplacement::class)($offer, OfferAnswer::Accepted, $this->manager, $to);
            } catch (ReplacementRefused $e) {
                return $e->getMessage();
            } finally {
                DB::table('rental_booking_offers')->delete();
            }
            $this->fail('refusal expected');
        };
        $noTariff = $this->product('notariff', 'Без тарифу', [], usedPrice: 100, tariff: false);
        $closed = $this->product('closed', 'Не здається', self::NEW_TIERS, usedPrice: 100, rentable: false);
        $booking = $this->booking();

        $this->assertStringContainsString('Бронь уже на цей товар, міняти нічого', $say($booking, $this->tent));
        $this->assertStringContainsString('Товар «Не здається» не здається в прокат: бронь на нього не переводиться', $say($booking, $closed));
        $priced = $say($booking, $noTariff);
        $this->assertStringContainsString('Для товару «Без тарифу»', $priced);
        $this->assertStringContainsString('не налаштовано тариф прокату', $priced);
        $this->assertStringContainsString('бронь не змінено', $priced);

        $out = $say($booking, $this->big, issueFirst: true);
        $this->assertStringContainsString('Річ за цією бронню вже видана', $out);
        $this->assertStringContainsString('Спершу річ приймають', $out);
    }

    /** P-211: the screen shows the refusal's words, unchanged — the title alone said only "not recorded". */
    public function test_the_screen_shows_the_words_of_the_refusal_when_the_unit_is_out(): void
    {
        $booking = $this->booking();
        app(OfferReplacement::class)($booking, $this->manager, 'Намет');
        app(IssueUnit::class)($booking, $this->unit('T-1'), $this->manager);
        $booking->update(['status' => BookingStatus::Paid]);

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'paid')
            ->callAction(TestAction::make('answer')->table($booking), ['answer' => 'accepted', 'replacement_id' => $this->big->id]);

        $this->assertNotificationBodyIs('Не записано', ReplacementRefused::unitOut()->getMessage());
    }

    public function test_the_screen_shows_the_figures_and_the_way_out_when_the_total_would_go_below_zero(): void
    {
        $cheap = $this->product('mat', 'Килимок', [1 => 100, 2 => 150, 3 => 200, 4 => 250, 5 => 300], usedPrice: 400);
        $booking = $this->booking();
        $this->discount($booking, '1250.60');
        app(OfferReplacement::class)($booking, $this->manager, 'Килимок');

        Livewire::test(ListBookingIssuance::class)->filterTable('status', 'request')
            ->callAction(TestAction::make('answer')->table($booking), ['answer' => 'accepted', 'replacement_id' => $cheap->id]);

        $this->assertNotificationBody('Не записано', 'Заміна товару в броні', 'замовлення не може коштувати менше за нуль', 'Сума була б', 'зменште знижку, а тоді міняйте');
    }
}
