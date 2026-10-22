<?php

namespace App\Modules\Customers;

use App\Models\User;
use App\Modules\Customers\Models\Client;
use App\Modules\Customers\Models\ClientEvent;
use App\Modules\Orders\Models\Order;
use Illuminate\Database\Eloquent\Collection;

/**
 * P-278: writes and reads the journal of a client: who corrected his name or phone, when, from what
 * to what, and from which order. One line per CHANGED field; a correction that changes nothing writes
 * nothing. Called by the action INSIDE its transaction: a correction that is undone leaves no line.
 * Replacing the client of an order with another is not a correction of anybody's data and is not here.
 * Nor is the claim of a client's history by an account (P-426): that is an act with a decision, not a changed field, and it
 * has its own record ({@see Models\AccountClaim}, shown on the same card). The journal keeps its meaning: one line per corrected field.
 */
final class ClientJournal
{
    /** How many lines the card shows; the rest is said by a number. */
    public const SHOWN = 50;

    /**
     * @param  array{name: ?string, phone: ?string}  $before
     * @param  array{name: ?string, phone: ?string}  $after
     * @return int how many lines were written
     */
    public static function corrected(?User $actor, Client $client, Order $order, array $before, array $after): int
    {
        $now = now();
        $written = 0;

        foreach (array_keys(ClientEvent::FIELDS) as $field) {
            if ($before[$field] === $after[$field]) {
                continue;
            }

            ClientEvent::create([
                'client_id' => $client->id,
                'actor_id' => $actor?->id,
                'order_id' => $order->id,
                'field' => $field,
                'old_value' => $before[$field],
                'new_value' => $after[$field],
                'occurred_at' => $now,
            ]);
            $written++;
        }

        return $written;
    }

    /**
     * The newest lines, actor and order loaded with them (`with`, not per line).
     *
     * @return array{lines: Collection<int, ClientEvent>, more: int}
     */
    public static function about(Client $client): array
    {
        $query = ClientEvent::query()->where('client_id', $client->id);
        $lines = (clone $query)->with(['actor', 'order'])->orderByDesc('occurred_at')->orderBy('id')->limit(self::SHOWN)->get();

        return ['lines' => $lines, 'more' => $lines->count() < self::SHOWN ? 0 : max(0, $query->count() - self::SHOWN)];
    }
}
