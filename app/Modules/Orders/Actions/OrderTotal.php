<?php

namespace App\Modules\Orders\Actions;

/**
 * P-199: what `orders.total_amount` means, in one place.
 *
 * It is what the client pays: the sum of the items minus the discount. Measured
 * 2026-10-10 on the imported orders: of the 14 with a discount, 14 have
 * total = items - discount and none has total = items (legacy wrote it so, and the
 * imported rows are the yardstick, ADR 0029).
 *
 * Shipping is deliberately not a parameter. The recipient pays the carrier on
 * receipt (owner, 2026-10-10), so the money never passes through the shop and
 * never enters the total; `shipping_amount` is empty in all 1 711 orders.
 *
 * {@see ReplaceBookedGear} and {@see ExtendBooking} do not call this: they move the
 * total by the difference of a line, which keeps the discount in it only while
 * this rule holds.
 */
final class OrderTotal
{
    public static function payable(string $itemsSum, string $discount): string
    {
        return bcsub($itemsSum, $discount, 4);
    }
}
