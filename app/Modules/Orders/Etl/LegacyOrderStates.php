<?php

namespace App\Modules\Orders\Etl;

use App\Modules\Orders\Enums\OrderStatus;

/**
 * P-63, decision 3: legacy `state_id` to our ladder, measured (six states,
 * fourteen pairs; docs/migration/07-order-model.md). This is the mapping for
 * the HISTORY of transitions only; the current status of every order stays
 * `returned` and is not derived from it.
 *
 * `deleted` has no code: deletion is an action here, not a state (P-52), so a
 * row touching it carries no transition.
 */
final class LegacyOrderStates
{
    public const MAP = [
        'new' => OrderStatus::Request,
        'processing' => OrderStatus::Processing,
        'paid' => OrderStatus::Paid,
        'shipped' => OrderStatus::Shipped,
        'completed' => OrderStatus::Returned,
    ];

    public const DELETED = 'deleted';

    /** Every state name that legacy log rows may carry; anything else stops the run. */
    public static function isKnown(string $state): bool
    {
        return $state === '' || $state === self::DELETED || isset(self::MAP[$state]);
    }

    /**
     * `[from, to]` as our statuses, or `null` when the row carries no
     * transition: the states are equal, `after` is empty, or one of them is `deleted`.
     * An empty `before` (the `create` row) is a null `from`, never a state.
     *
     * @return array{0: ?OrderStatus, 1: OrderStatus}|null
     */
    public static function transition(string $before, string $after): ?array
    {
        if ($before === $after || $after === '' || $before === self::DELETED || $after === self::DELETED) {
            return null;
        }

        return [self::MAP[$before] ?? null, self::MAP[$after]];
    }
}
