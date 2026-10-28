<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * P-83, docs/tasks/P-83-order-transition.md. Any status into any status, by
 * one operation that writes the event and the status together.
 */
class OrderTransitionTest extends TestCase
{
    use RefreshDatabase;

    private function order(OrderStatus $status = OrderStatus::Request): Order
    {
        $client = Client::create(['name' => 'Transition Client', 'source_site' => 'prokat']);

        return Order::create([
            'site' => 'prokat', 'customer_id' => $client->id, 'status' => $status, 'channel' => OrderChannel::Site,
            'currency' => 'UAH', 'total_amount' => '100', 'discount_amount' => '0', 'shipping_amount' => '0',
        ]);
    }

    private function manager(): User
    {
        return User::factory()->create();
    }

    private function transition(Order $order, OrderStatus $to, ?User $actor = null, ?string $note = null): ?OrderEvent
    {
        return (new TransitionOrder)($order, $to, $actor ?? $this->manager(), $note);
    }

    public function test_a_transition_writes_the_event_and_the_status_together(): void
    {
        $order = $this->order();
        $actor = $this->manager();

        $event = $this->transition($order, OrderStatus::Processing, $actor, 'took it');

        $this->assertSame(OrderStatus::Processing, $order->status, 'the caller model is in sync');
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
        $this->assertSame(1, $order->events()->count());
        $this->assertSame(OrderEventType::Transition, $event->type);
        $this->assertSame($actor->id, $event->actor_id);
        $this->assertSame(OrderStatus::Request, $event->from_status);
        $this->assertSame(OrderStatus::Processing, $event->to_status);
        $this->assertNotNull($event->occurred_at);
        $this->assertSame('took it', $event->note);
    }

    public function test_a_failed_event_write_leaves_the_status_alone(): void
    {
        $order = $this->order();
        $ghost = new User;
        $ghost->exists = true;
        $ghost->id = 987654;

        try {
            $this->transition($order, OrderStatus::Paid, $ghost);
            $this->fail('the event insert should violate the actor foreign key');
        } catch (QueryException) {
        }

        $this->assertSame('request', DB::table('orders')->where('id', $order->id)->value('status'));
        $this->assertSame(0, OrderEvent::count());
    }

    public function test_a_failed_status_write_removes_the_event(): void
    {
        $order = $this->order();
        $armed = true;
        Order::updating(function () use (&$armed) {
            if ($armed) {
                throw new \RuntimeException('boom');
            }
        });

        try {
            $this->transition($order, OrderStatus::Paid);
            $this->fail('the status write was made to fail');
        } catch (\RuntimeException) {
        } finally {
            $armed = false; // the listener cannot be unregistered one by one; it goes inert
        }

        $this->assertSame(0, OrderEvent::count(), 'the event is rolled back with the status');
        $this->assertSame('request', DB::table('orders')->where('id', $order->id)->value('status'));
    }

    public function test_status_cannot_be_changed_any_other_way(): void
    {
        $order = $this->order();

        foreach ([
            fn () => $order->update(['status' => OrderStatus::Paid]),
            function () use ($order) {
                $order->status = OrderStatus::Paid;
                $order->save();
            },
            fn () => $order->forceFill(['status' => OrderStatus::Paid])->save(),
            fn () => Order::find($order->id)->update(['status' => 'paid']),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} changed the status");
            } catch (LogicException) {
            }
            $order->refresh();
            $this->assertSame(OrderStatus::Request, $order->status);
        }

        $this->assertSame('request', DB::table('orders')->where('id', $order->id)->value('status'));
        $this->assertSame(0, OrderEvent::count());
    }

    public function test_the_window_is_closed_for_other_orders_and_after_the_operation(): void
    {
        $a = $this->order();
        $b = $this->order();

        $this->transition($a, OrderStatus::Processing);

        $this->expectException(LogicException::class);
        $a->update(['status' => OrderStatus::Paid]);
        $this->assertSame(OrderStatus::Request, $b->fresh()->status);
    }

    public function test_other_fields_of_an_order_still_save_normally_and_creation_sets_status(): void
    {
        $order = $this->order(OrderStatus::Returned);

        $order->update(['comment' => 'still editable']);

        $this->assertSame('still editable', $order->fresh()->comment);
        $this->assertSame(OrderStatus::Returned, $order->fresh()->status);
    }

    public function test_an_application_event_without_an_actor_is_impossible(): void
    {
        $order = $this->order();

        $this->expectException(LogicException::class);
        OrderEvent::create([
            'order_id' => $order->id, 'type' => OrderEventType::Transition,
            'from_status' => OrderStatus::Request, 'to_status' => OrderStatus::Paid, 'occurred_at' => now(),
        ]);
    }

    public function test_the_operation_refuses_an_unsaved_actor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->transition($this->order(), OrderStatus::Paid, new User);
    }

    public function test_imported_events_without_an_actor_stay_valid(): void
    {
        $order = $this->order();

        $event = OrderEvent::create([
            'order_id' => $order->id, 'type' => OrderEventType::Process, 'legacy_id' => 777001,
            'from_status' => OrderStatus::Request, 'to_status' => OrderStatus::Processing, 'occurred_at' => now(),
        ]);

        $this->assertNull($event->fresh()->actor_id);
        $this->assertSame(1, OrderEvent::whereNull('actor_id')->count());
    }

    public function test_from_status_is_the_current_state_not_a_stale_or_forged_one(): void
    {
        $order = $this->order();
        $stale = Order::find($order->id);

        $this->transition($order, OrderStatus::Paid);

        $stale->forceFill(['status' => OrderStatus::Returned])->syncOriginal();
        $stale->status = OrderStatus::Request;

        $event = $this->transition($stale, OrderStatus::Issued);

        $this->assertSame(OrderStatus::Paid, $event->from_status, 'read from the row, not from the stale model');
        $this->assertSame(OrderStatus::Issued, $order->fresh()->status);
    }

    public function test_a_transition_into_the_same_state_writes_no_event(): void
    {
        $order = $this->order(OrderStatus::Paid);

        $this->assertNull($this->transition($order, OrderStatus::Paid));
        $this->assertSame(0, OrderEvent::count());
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    public function test_the_stale_model_is_the_same_state_when_the_row_already_has_it(): void
    {
        $order = $this->order();
        $stale = Order::find($order->id);
        $this->transition($order, OrderStatus::Paid);

        $this->assertNull($this->transition($stale, OrderStatus::Paid), 'the row is already paid');
        $this->assertSame(1, OrderEvent::count());
        $this->assertSame(OrderStatus::Paid, $stale->status);
    }

    public function test_any_state_into_any_state_including_backwards(): void
    {
        $order = $this->order();
        $actor = $this->manager();

        foreach (OrderStatus::cases() as $from) {
            foreach (OrderStatus::cases() as $to) {
                if ($from === $to) {
                    continue;
                }
                $this->transition($order, $from, $actor);
                $before = OrderEvent::count();
                $event = $this->transition($order, $to, $actor);
                $this->assertSame($before + 1, OrderEvent::count());
                $this->assertSame($from, $event->from_status);
                $this->assertSame($to, $order->fresh()->status);
            }
        }
    }

    public function test_a_transition_leaves_other_orders_alone(): void
    {
        $mine = $this->order(OrderStatus::Returned);
        $other = $this->order(OrderStatus::Returned);

        $this->transition($mine, OrderStatus::Processing);

        $this->assertSame(1, Order::where('status', OrderStatus::Returned->value)->count());
        $this->assertSame(OrderStatus::Returned, $other->fresh()->status);
        $this->assertSame(0, $other->events()->count());
    }
}
