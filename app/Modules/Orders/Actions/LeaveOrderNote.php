<?php

namespace App\Modules\Orders\Actions;

use App\Models\User;
use App\Modules\Orders\Enums\OrderEventType;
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
 * Works on a migrated order too (P-222): the reconciliation of the import counts
 * only events that carry a `legacy_id` (OrderReconciler::migratedEvents), so a
 * note of ours, which never has one, is invisible to it. The note is the only
 * thing a manager may add to a migrated order; the rest stays read-only (P-85).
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

        return OrderEvent::create([
            'order_id' => $order->getKey(),
            'type' => OrderEventType::Comment,
            'actor_id' => $actor->getKey(),
            'occurred_at' => now(),
            'note' => $text,
        ]);
    }
}
