<?php

namespace App\Modules\Orders\Actions;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Messaging\NoticeLedger;
use App\Modules\Orders\Messaging\OrderMoment;
use App\Modules\Orders\Messaging\OrderNotifier;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

use function Illuminate\Support\defer;

/**
 * P-83: the only way an order changes status. "This table, and only this
 * table, changes the order's state" (order-schema.md, `order_events`).
 *
 * One operation, one transaction: the event is written and `orders.status`
 * is updated together, or neither. Any status into any status is allowed
 * (no matrix, by decision: ADR 0010 shows the conflict and the manager
 * decides); what the system keeps is that every step is an event with a
 * person, a time and a transition.
 *
 *  - the actor is a persisted `User`, never null;
 *  - `from_status` is read from the row under `FOR UPDATE`, never taken from
 *    the caller or from the possibly stale in-memory model;
 *  - a transition into the status the order already has writes nothing.
 *
 * Only our own orders (`legacy_id IS NULL`) may change status here (P-85,
 * ADR 0029): an imported one is refused, whatever the target status.
 *
 * P-376: taking a request in hand (`request` into `processing`, nothing else) tells the buyer - legacy's
 * `order.process`, row 3. It is said after the transaction has committed, and the notifier never throws, so
 * a channel that fails does not undo the transition. Any other step tells nobody (legacy keeps those off).
 *
 * Order's `updating` hook refuses a dirty `status` unless {@see self::isOpenFor()}
 * says this class opened the window for that very order.
 */
final class TransitionOrder
{
    /** @var array<int, true> order ids whose status this class is writing right now */
    private static array $open = [];

    /** @return OrderEvent|null the event written, null when the order was already in `$to` */
    public function __invoke(Order $order, OrderStatus $to, User $actor, ?string $note = null): ?OrderEvent
    {
        if (! $order->exists) {
            throw new InvalidArgumentException('Only a stored order can change status.');
        }
        if (! $actor->exists) {
            throw new InvalidArgumentException('A transition needs a stored actor.');
        }

        $event = DB::transaction(function () use ($order, $to, $actor, $note): ?OrderEvent {
            $current = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            // P-85, ADR 0029: `legacy_id IS NULL` means "ours". Read from the
            // locked row, not from the caller's model.
            if ($current->legacy_id !== null) {
                throw ImportedOrderIsReadOnly::make();
            }

            $from = $current->status;

            if ($from === $to) {
                $order->setRawAttributes($current->getAttributes(), true);

                return null;
            }

            $event = OrderEvent::create([
                'order_id' => $current->getKey(),
                'type' => OrderEventType::Transition,
                'actor_id' => $actor->getKey(),
                'from_status' => $from,
                'to_status' => $to,
                'occurred_at' => now(),
                'note' => $note,
            ]);

            self::through($current->getKey(), function () use ($current, $to): void {
                $current->status = $to;
                $current->save();
            });

            $order->setRawAttributes($current->getAttributes(), true);

            // P-382: the letter is promised with the transition, in its transaction; a promise nobody settles is "not tried".
            if ($to === OrderStatus::Processing && $from === OrderStatus::Request) {
                NoticeLedger::promise($current, OrderMoment::TakenIntoWork);
            }

            return $event;
        });

        if ($event !== null && $to === OrderStatus::Processing && $event->from_status === OrderStatus::Request) {
            // P-376: after the response, not in it, so the manager does not wait for the letter; always, because the
            // transition is already committed and must be told even if the response then breaks.
            defer(fn () => app(OrderNotifier::class)($order, OrderMoment::TakenIntoWork), always: true);
        }

        return $event;
    }

    public static function isOpenFor(Order $order): bool
    {
        return isset(self::$open[$order->getKey()]);
    }

    private static function through(int|string $orderId, Closure $write): void
    {
        self::$open[$orderId] = true;
        try {
            $write();
        } finally {
            unset(self::$open[$orderId]);
        }
    }
}
