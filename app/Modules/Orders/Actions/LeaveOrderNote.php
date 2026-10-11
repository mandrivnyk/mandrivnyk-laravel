<?php

namespace App\Modules\Orders\Actions;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Exceptions\ImportedOrderIsReadOnly;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use InvalidArgumentException;

/**
 * P-220: a manager's note in the journal of an order. One `comment` event with
 * an actor and a time (ADR 0013); it changes nothing else about the order.
 *
 * Written only by this operation, from the button's press, never by a render
 * (P-194). The journal is history: nothing here edits or deletes a note, a
 * mistake is corrected by the next note.
 *
 * Only our own orders (`legacy_id IS NULL`, ADR 0029): the reconciliation of
 * the import counts every event of a migrated order against legacy's journal
 * (OrderReconciler), so a foreign event there would turn it red.
 */
final class LeaveOrderNote
{
    public const MAX_LENGTH = 255;

    public function __invoke(Order $order, User $actor, string $text): OrderEvent
    {
        if (! $order->exists) {
            throw new InvalidArgumentException('Only a stored order takes a note.');
        }
        if (! $actor->exists) {
            throw new InvalidArgumentException('A note needs a stored actor.');
        }

        $text = trim($text);

        if ($text === '') {
            throw new InvalidArgumentException('A note needs text.');
        }
        if (mb_strlen($text) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A note is at most '.self::MAX_LENGTH.' characters.');
        }

        // Read from the stored row, not from the caller's possibly stale model.
        if (Order::query()->whereKey($order->getKey())->whereNotNull('legacy_id')->exists()) {
            throw ImportedOrderIsReadOnly::forNote();
        }

        return OrderEvent::create([
            'order_id' => $order->getKey(),
            'type' => OrderEventType::Comment,
            'actor_id' => $actor->getKey(),
            'occurred_at' => now(),
            'note' => $text,
        ]);
    }
}
