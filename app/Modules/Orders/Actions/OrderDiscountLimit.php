<?php

namespace App\Modules\Orders\Actions;

/**
 * P-204: a discount cannot exceed what it is given on, or the order costs less
 * than nothing ("we owe the client"; money going back is its own fact with an actor,
 * P-183, never a negative total). Equal is allowed: a hundred percent. Above it is
 * refused with both figures, never cut down silently, so the person sees the
 * number was not accepted.
 *
 * The one place for the rule; {@see CreateOrder} and {@see EditOrder} both call it
 * right before they write `total_amount` via {@see OrderTotal::payable()}. There is no
 * legacy measure for this case (0 imported orders have a discount above or equal
 * to their items, measured 2026-10-10), so the rule is ours.
 */
final class OrderDiscountLimit
{
    public static function assertWithin(string $itemsSum, string $discount): void
    {
        if (bccomp($discount, $itemsSum, 4) > 0) {
            throw OrderEditRefused::discountAboveSum(self::show($itemsSum), self::show($discount));
        }
    }

    /** `1250.6000` -> `1250.6`, `500.0000` -> `500`: the zeros of the storage scale are not the person's. */
    private static function show(string $amount): string
    {
        return str_contains($amount, '.') ? rtrim(rtrim($amount, '0'), '.') : $amount;
    }
}
