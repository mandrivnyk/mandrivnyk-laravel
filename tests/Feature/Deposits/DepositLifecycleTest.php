<?php

namespace Tests\Feature\Deposits;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\CreateOrder;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Rental\Actions\ReturnDeposit;
use App\Modules\Rental\Actions\TakeDeposit;
use App\Modules\Rental\Actions\WithholdDeposit;
use App\Modules\Rental\Enums\DepositKind;
use App\Modules\Rental\Enums\DepositStatus;
use App\Modules\Rental\Enums\FleetUnitStatus;
use App\Modules\Rental\Exceptions\DepositRefused;
use App\Modules\Rental\Models\Deposit;
use App\Modules\Rental\Models\FleetUnit;
use App\Modules\Rental\Models\RentalShopSetting;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\Concerns\MakesDepositFixtures;
use Tests\TestCase;

/**
 * P-168 (ADR 0015, ADR 0013): a deposit is taken, returned and withheld by a person, and each act
 * leaves a row of `deposits` and an event of the order with that person.
 */
class DepositLifecycleTest extends TestCase
{
    use MakesDepositFixtures;
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->depositLocation();
        $this->manager = User::factory()->fullAccess()->create();
    }

    /** Three lines: 3800 + 2 x 1000 + 500 = 6300 (the P-149 fixture). */
    private function order(bool $issued = true): Order
    {
        static $n = 0;
        $n++;
        $client = Client::create(['name' => 'Іван', 'phone' => '+38 (067) 123-45-67', 'phone_key' => '671234567', 'source_site' => 'prokat']);
        $lines = [
            ['product_id' => $this->depositProduct("a{$n}", ['used' => 3800, 'new' => 5420])->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1],
            ['product_id' => $this->depositProduct("b{$n}", ['used' => 1000])->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 2],
            ['product_id' => $this->depositProduct("c{$n}", ['new' => 500])->id, 'date_from' => '2030-02-05', 'date_to' => '2030-02-08', 'quantity' => 1],
        ];

        $order = (new CreateOrder)($this->manager, $client->id, null, $lines)->order->fresh();

        return $issued ? $this->markIssued($order) : $order;
    }

    private function unit(): FleetUnit
    {
        static $n = 0;
        $n++;
        $product = $this->depositProduct("tracked{$n}", ['used' => 100], ['tracks_units' => true]);

        return FleetUnit::create([
            'catalogue_product_id' => $product->id, 'inventory_no' => "INV-{$n}", 'size' => 'M',
            'current_location_id' => $this->depositLocation()->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => now()->toDateString(),
        ]);
    }

    private function take(Order $order, float $amount = 6300): Deposit
    {
        return (new TakeDeposit)($order, DepositKind::Cash, $this->manager, $amount);
    }

    /** @return list<OrderEvent> */
    private function depositEvents(Order $order): array
    {
        return OrderEvent::where('order_id', $order->id)->whereIn('type', array_map(fn ($t) => $t->value, OrderEventType::deposit()))->orderBy('id')->get()->all();
    }

    public function test_taking_cash_writes_a_row_that_names_every_field_and_an_event_with_the_actor(): void
    {
        $order = $this->order();

        $deposit = $this->take($order, 6000)->fresh();

        $this->assertSame($order->id, $deposit->order_id);
        $this->assertSame(DepositKind::Cash, $deposit->kind);
        $this->assertSame(DepositStatus::Held, $deposit->status);
        $this->assertSame('6300.00', $deposit->expected_amount, 'what the rule expected, apart from what was taken');
        $this->assertSame('6000.00', $deposit->held_amount, 'what the manager said was taken');
        $this->assertEqualsWithDelta(now()->timestamp, $deposit->held_at->timestamp, 5);
        $this->assertSame($this->manager->id, $deposit->held_by);
        foreach (['returned_amount', 'returned_at', 'returned_by', 'withheld_amount', 'withheld_reason', 'withheld_fleet_unit_id', 'document_kind', 'card_mask', 'card_token', 'provider_operation_id'] as $empty) {
            $this->assertNull($deposit->{$empty}, $empty);
        }

        [$event] = $this->depositEvents($order);
        $this->assertSame(OrderEventType::DepositHeld, $event->type);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame('Готівка 6 000 грн', $event->note);
        $this->assertSame($deposit->id, $order->deposits()->sole()->id);
    }

    public function test_a_document_has_a_kind_and_no_amount_and_cash_plus_document_is_two_rows(): void
    {
        $order = $this->order();

        $doc = (new TakeDeposit)($order, DepositKind::Document, $this->manager, null, '  Водійські права ')->fresh();
        $cash = $this->take($order, 3150)->fresh();

        $this->assertSame('Водійські права', $doc->document_kind);
        $this->assertNull($doc->held_amount);
        $this->assertNull($doc->expected_amount);
        $this->assertSame(DepositStatus::Held, $doc->status);
        $this->assertSame('3150.00', $cash->expected_amount, 'with a document held the order expects the share of its OWN percent (50)');
        $this->assertSame(2, $order->deposits()->count());
        $this->assertSame('Документ: Водійські права', $this->depositEvents($order)[0]->note);
    }

    public function test_a_change_of_the_rule_after_the_order_does_not_move_the_numbers(): void
    {
        $order = $this->order();
        (new TakeDeposit)($order, DepositKind::Document, $this->manager, null, 'Паспорт');
        $before = $this->take($order, 3150)->fresh();

        RentalShopSetting::current()->update(['deposit_document_percent' => 20]);
        $after = $this->take($order->fresh(), 3150)->fresh();

        $this->assertSame('3150.00', $before->expected_amount);
        $this->assertSame('3150.00', $after->expected_amount, 'the order keeps the percent it was made with');
        $this->assertSame('3150.00', $before->fresh()->expected_amount, 'a row taken earlier is untouched');
    }

    public function test_an_individual_deposit_is_what_a_money_row_expects(): void
    {
        $order = $this->order();
        $order->update(['deposit_custom_amount' => 2500, 'deposit_custom_note' => 'знижено за домовленістю']);

        $this->assertSame('2500.00', $this->take($order->fresh(), 2500)->fresh()->expected_amount);
    }

    public function test_taking_is_refused_without_an_amount_or_a_document_kind_or_with_an_amount_on_a_document(): void
    {
        $order = $this->order();

        foreach ([
            fn () => (new TakeDeposit)($order, DepositKind::Cash, $this->manager, null),
            fn () => (new TakeDeposit)($order, DepositKind::Transfer, $this->manager, 0.0),
            fn () => (new TakeDeposit)($order, DepositKind::Document, $this->manager, null, '  '),
            fn () => (new TakeDeposit)($order, DepositKind::Document, $this->manager, 100.0, 'Паспорт'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('refusal expected');
            } catch (DepositRefused) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, Deposit::count());
        $this->assertSame([], $this->depositEvents($order));
    }

    // ---- P-188: not before the first issue of the order -----------------------------------

    /** A unit of the model the booking holds, so that the real IssueUnit can issue it. */
    private function unitOf(\App\Modules\Rental\Models\RentalBooking $booking): FleetUnit
    {
        static $n = 0;
        $n++;
        \App\Modules\Rental\Models\CatalogueProduct::whereKey($booking->catalogue_product_id)->update(['tracks_units' => true]);

        return FleetUnit::create([
            'catalogue_product_id' => $booking->catalogue_product_id, 'inventory_no' => "P188-{$n}", 'size' => 'M',
            'current_location_id' => $this->depositLocation()->id, 'status' => FleetUnitStatus::Ready, 'acquired_at' => now()->toDateString(),
        ]);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, \App\Modules\Rental\Models\RentalBooking> */
    private function bookingsOf(Order $order)
    {
        return \App\Modules\Rental\Models\RentalBooking::where('order_id', $order->id)->orderBy('id')->get();
    }

    private function issue(\App\Modules\Rental\Models\RentalBooking $booking): void
    {
        (new \App\Modules\Rental\Actions\IssueUnit(app(\App\Modules\Rental\Fleet\UnitAvailability::class)))($booking, $this->unitOf($booking), $this->manager);
    }

    public function test_a_deposit_is_refused_on_an_order_with_nothing_issued_and_the_refusal_says_why(): void
    {
        $order = $this->order(issued: false);
        $this->assertSame(3, $this->bookingsOf($order)->count());

        foreach (['request', 'verbal', 'paid', 'cancelled'] as $status) {
            \Illuminate\Support\Facades\DB::table('rental_bookings')->where('order_id', $order->id)->update(['status' => $status]);
            try {
                $this->take($order->fresh());
                $this->fail("a deposit was taken while every booking is {$status}");
            } catch (DepositRefused $e) {
                $this->assertSame(DepositRefused::beforeIssue()->getMessage(), $e->getMessage());
                $this->assertStringContainsString('при видачі, а не раніше', $e->getMessage());
            }
        }
        $this->assertSame(0, Deposit::count());
        $this->assertSame([], $this->depositEvents($order));
        foreach ([DepositKind::Transfer, DepositKind::Document] as $kind) {
            try {
                (new TakeDeposit)($order->fresh(), $kind, $this->manager, $kind === DepositKind::Document ? null : 100, $kind === DepositKind::Document ? 'Паспорт' : null);
                $this->fail('refused for every kind');
            } catch (DepositRefused) {
            }
        }
        $this->assertSame(0, Deposit::count());
    }

    public function test_after_the_first_real_issue_of_one_booking_the_deposit_is_taken_though_two_are_still_not_out(): void
    {
        $order = $this->order(issued: false);
        $this->issue($this->bookingsOf($order)->first());

        $this->assertSame(['issued', 'request', 'request'], $this->bookingsOf($order)->map(fn ($b) => $b->status->value)->all());
        $deposit = $this->take($order->fresh());

        $this->assertSame(DepositStatus::Held, $deposit->fresh()->status);
        $this->assertCount(1, $this->depositEvents($order));
    }

    public function test_a_booking_already_returned_counts_as_issued(): void
    {
        $order = $this->order(issued: false);
        \Illuminate\Support\Facades\DB::table('rental_bookings')->where('order_id', $order->id)->limit(1)->update(['status' => 'returned']);

        $this->assertSame(DepositStatus::Held, $this->take($order->fresh())->status);
    }

    public function test_issuing_without_a_deposit_stays_possible_and_leaves_none(): void
    {
        $order = $this->order(issued: false);
        foreach ($this->bookingsOf($order) as $booking) {
            $this->issue($booking);
        }

        $this->assertSame(['issued', 'issued', 'issued'], $this->bookingsOf($order)->map(fn ($b) => $b->status->value)->all());
        $this->assertSame(0, Deposit::count(), 'issuing neither needs a deposit nor makes one: the rule is one-sided');
    }

    public function test_an_imported_order_takes_no_deposit_here(): void
    {
        $order = $this->order();
        $order->update(['legacy_id' => 777]);

        $this->expectException(DepositRefused::class);
        try {
            $this->take($order->fresh());
        } finally {
            $this->assertSame(0, Deposit::count());
        }
    }

    public function test_a_full_return_closes_the_deposit_with_the_sum_the_person_and_an_event(): void
    {
        $order = $this->order();
        $deposit = $this->take($order);
        $other = User::factory()->fullAccess()->create();

        (new ReturnDeposit)($deposit, $other);
        $deposit = $deposit->fresh();

        $this->assertSame(DepositStatus::Returned, $deposit->status);
        $this->assertSame('6300.00', $deposit->returned_amount);
        $this->assertSame($other->id, $deposit->returned_by);
        $this->assertSame($this->manager->id, $deposit->held_by, 'the one who took is not overwritten');
        $this->assertNotNull($deposit->returned_at);
        $this->assertNull($deposit->withheld_amount);

        $events = $this->depositEvents($order);
        $this->assertSame([OrderEventType::DepositHeld, OrderEventType::DepositReturned], array_map(fn ($e) => $e->type, $events));
        $this->assertSame($other->id, $events[1]->actor_id);
        $this->assertSame('Повернуто повністю: Готівка 6 300 грн', $events[1]->note);
    }

    public function test_a_document_is_returned_without_a_sum(): void
    {
        $order = $this->order();
        $doc = (new TakeDeposit)($order, DepositKind::Document, $this->manager, null, 'Паспорт');

        (new ReturnDeposit)($doc, $this->manager);

        $doc = $doc->fresh();
        $this->assertSame(DepositStatus::Returned, $doc->status);
        $this->assertNull($doc->returned_amount);
        $this->assertSame('Документ повернуто: Паспорт', $this->depositEvents($order)[1]->note);
    }

    public function test_a_part_withheld_names_the_sum_the_reason_and_the_unit_and_differs_from_a_full_return(): void
    {
        $order = $this->order();
        $deposit = $this->take($order);
        $unit = $this->unit();

        (new WithholdDeposit)($deposit, $this->manager, 5000, '  порвано тент ', $unit);
        $deposit = $deposit->fresh();

        $this->assertSame(DepositStatus::PartiallyReturned, $deposit->status);
        $this->assertSame('5000.00', $deposit->returned_amount);
        $this->assertSame('1300.00', $deposit->withheld_amount);
        $this->assertSame('порвано тент', $deposit->withheld_reason);
        $this->assertSame($unit->id, $deposit->withheld_fleet_unit_id);
        $this->assertSame($this->manager->id, $deposit->returned_by);
        $this->assertNotNull($deposit->returned_at);

        $event = $this->depositEvents($order)[1];
        $this->assertSame(OrderEventType::DepositWithheld, $event->type);
        $this->assertSame($this->manager->id, $event->actor_id);
        $this->assertSame("Утримано 1 300 грн, повернуто 5 000 грн; одиниця {$unit->inventory_no}", $event->note);
    }

    public function test_withholding_everything_is_withheld_not_partially_returned(): void
    {
        $deposit = $this->take($this->order());

        (new WithholdDeposit)($deposit, $this->manager, 0, 'загублено', $this->unit());

        $deposit = $deposit->fresh();
        $this->assertSame(DepositStatus::Withheld, $deposit->status);
        $this->assertSame('0.00', $deposit->returned_amount);
        $this->assertSame('6300.00', $deposit->withheld_amount);
    }

    public function test_withholding_is_refused_without_a_reason_a_unit_or_with_sums_that_do_not_add_up(): void
    {
        $order = $this->order();
        $deposit = $this->take($order);
        $unit = $this->unit();

        foreach ([
            'no reason' => fn () => (new WithholdDeposit)($deposit, $this->manager, 100, ' ', $unit),
            'null reason' => fn () => (new WithholdDeposit)($deposit, $this->manager, 100, null, $unit),
            'no unit' => fn () => (new WithholdDeposit)($deposit, $this->manager, 100, 'бо так', null),
            'more than held' => fn () => (new WithholdDeposit)($deposit, $this->manager, 6300.01, 'x', $unit),
            'negative' => fn () => (new WithholdDeposit)($deposit, $this->manager, -1, 'x', $unit),
            'nothing withheld' => fn () => (new WithholdDeposit)($deposit, $this->manager, 6300, 'x', $unit),
            'reason too long' => fn () => (new WithholdDeposit)($deposit, $this->manager, 100, str_repeat('я', 1001), $unit),
        ] as $name => $attempt) {
            try {
                $attempt();
                $this->fail("{$name}: refusal expected");
            } catch (DepositRefused) {
                $this->addToAssertionCount(1);
            }
        }

        $deposit = $deposit->fresh();
        $this->assertSame(DepositStatus::Held, $deposit->status, 'every refusal leaves the deposit on hand');
        $this->assertNull($deposit->withheld_amount);
        $this->assertCount(1, $this->depositEvents($order), 'and writes no event');
    }

    public function test_a_document_cannot_be_withheld_not_even_partly(): void
    {
        $doc = (new TakeDeposit)($this->order(), DepositKind::Document, $this->manager, null, 'Паспорт');

        $this->expectException(DepositRefused::class);
        (new WithholdDeposit)($doc, $this->manager, 0, 'x', $this->unit());
    }

    public function test_a_closed_deposit_is_not_closed_twice(): void
    {
        $order = $this->order();
        $deposit = $this->take($order);
        (new ReturnDeposit)($deposit, $this->manager);

        foreach ([
            fn () => (new ReturnDeposit)($deposit, $this->manager),
            fn () => (new WithholdDeposit)($deposit, $this->manager, 0, 'x', $this->unit()),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('refusal expected');
            } catch (DepositRefused) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertCount(2, $this->depositEvents($order));
    }

    public function test_a_deposit_event_without_a_person_cannot_be_written(): void
    {
        $order = $this->order();

        foreach (OrderEventType::deposit() as $type) {
            try {
                OrderEvent::create(['order_id' => $order->id, 'type' => $type, 'actor_id' => null, 'occurred_at' => now()]);
                $this->fail("{$type->value} without an actor was written");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_failed_event_leaves_no_deposit_behind(): void
    {
        $order = $this->order();
        $key = 'eloquent.creating: '.OrderEvent::class;
        Event::listen($key, fn () => throw new RuntimeException('journal is down'));

        try {
            $this->take($order);
            $this->fail('expected');
        } catch (RuntimeException) {
            $this->assertSame(0, Deposit::count(), 'the row and its event are one transaction');
        } finally {
            Event::forget($key);
        }
    }

    public function test_an_unsaved_actor_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TakeDeposit)($this->order(), DepositKind::Cash, new User(['name' => 'x']), 100);
    }

    public function test_the_model_still_refuses_a_document_with_a_withheld_part(): void
    {
        $doc = (new TakeDeposit)($this->order(), DepositKind::Document, $this->manager, null, 'Паспорт');
        $doc->withheld_amount = 10;

        $this->expectException(DomainException::class);
        $doc->save();
    }

    /**
     * P-211: the refusals above are caught by class; the person reads the words. Each of these is the
     * decision a manager is told, so the CORE of its text is pinned (not the whole string).
     */
    public function test_the_refusals_that_carry_a_decision_say_it_in_words(): void
    {
        $say = function (callable $attempt): string {
            try {
                $attempt();
            } catch (DepositRefused $e) {
                return $e->getMessage();
            }
            $this->fail('refusal expected');
        };

        $imported = $this->order();
        $imported->update(['legacy_id' => 778]);
        $this->assertStringContainsString('Заставу перенесеного замовлення тут не беруть і не повертають', $say(fn () => $this->take($imported->fresh())));

        $order = $this->order();
        $deposit = $this->take($order);
        $unit = $this->unit();
        $withhold = fn (float $returned, ?string $reason, ?FleetUnit $on) => fn () => (new WithholdDeposit)($deposit, $this->manager, $returned, $reason, $on);

        $this->assertStringContainsString('Утримання без причини не буває', $say($withhold(100, ' ', $unit)));
        $this->assertStringContainsString('Утримання без одиниці не буває', $say($withhold(100, 'бо так', null)));
        $this->assertStringContainsString('Повернути можна від нуля до взятої суми', $say($withhold(6300.01, 'x', $unit)));
        $this->assertStringContainsString('Утримувати нічого', $say($withhold(6300, 'x', $unit)));
        $this->assertStringContainsString('Це повне повернення', $say($withhold(6300, 'x', $unit)));

        $doc = (new TakeDeposit)($this->order(), DepositKind::Document, $this->manager, null, 'Паспорт');
        $this->assertStringContainsString('він або в нас, або повернутий', $say(fn () => (new WithholdDeposit)($doc, $this->manager, 0, 'x', $unit)));

        (new ReturnDeposit)($deposit, $this->manager);
        $this->assertStringContainsString('лише ту, що на руках', $say(fn () => (new ReturnDeposit)($deposit, $this->manager)));
        $this->assertStringContainsString('Заставу вже закрито або ще не взято', $say($withhold(0, 'x', $unit)));
    }
}
