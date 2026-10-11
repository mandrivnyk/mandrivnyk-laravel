<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Models\Order;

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
 * P-205: and the total is never below zero, whoever writes it. {@see self::set()} is the ONE
 * way to write `orders.total_amount` in app/ (the importer's copy of the legacy figure
 * and the zero of a fresh row aside); a test walks app/ and goes red on any other
 * (OrderTotalHasOneWriterTest). The rule is here and not in a model hook on purpose: a hook
 * would also judge the imported rows, and the legacy owns what it has (ADR 0029, P-167).
 * {@see ReplaceBookedGear} and {@see ExtendBooking} move the total by the difference of a
 * line, which keeps the discount in it only while the rule above holds, and they write it
 * through here; their refusal is {@see OrderEditRefused} and crosses the module border as is.
 */
final class OrderTotal
{
    public static function payable(string $itemsSum, string $discount): string
    {
        return bcsub($itemsSum, $discount, 4);
    }

    /**
     * The one write of `orders.total_amount` after the row exists. Zero is allowed (a hundred percent
     * discount, P-204); below it is refused with the action and both figures, never cut to zero.
     * Throws before anything is assigned; the caller's transaction undoes what it did before.
     */
    public static function set(Order $order, string $total, string $action): void
    {
        if (bccomp($total, '0', 4) < 0) {
            throw OrderEditRefused::totalBelowZero($action, self::show((string) $order->total_amount), self::show($total));
        }
        $order->forceFill(['total_amount' => $total])->save();
    }

    /** `1250.6000` -> `1250.6`, `500.0000` -> `500`: the zeros of the storage scale are not the person's. */
    public static function show(string $amount): string
    {
        return str_contains($amount, '.') ? rtrim(rtrim($amount, '0'), '.') : $amount;
    }
}
