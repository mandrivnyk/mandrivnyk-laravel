<?php

namespace App\Modules\Suppliers\Matching;

use App\Modules\Suppliers\Models\StockSyncSupplier;

/**
 * P-488: the used variant's price is DERIVED from the new one, carried over from
 * `shopStocksyncUsedPolicy::price()`: the new price times the multiplier (0.7 by default), rounded UP
 * to a multiple of the step (100 by default).
 *
 * The card's own example, and the test's: 1500 -> 1050 -> 1100. 999 -> 699.3 -> 700. 100 -> 70 -> 100.
 * A new price of zero gives zero, never a floor of 100.
 *
 * This is content, not structure: the numbers live in the supplier's profile (`used_multiplier`,
 * `used_round`) and are not touched here.
 */
class UsedPrice
{
    public const DEFAULT_MULTIPLIER = 0.7;

    public const DEFAULT_ROUND = 100;

    public static function of(float $newPrice, float $multiplier = self::DEFAULT_MULTIPLIER, int $round = self::DEFAULT_ROUND): float
    {
        if ($newPrice <= 0) {
            return 0.0;
        }
        $price = $newPrice * ($multiplier > 0 ? $multiplier : self::DEFAULT_MULTIPLIER);
        $round = max(1, $round);

        return ceil($price / $round) * $round;
    }

    public static function ofSupplier(float $newPrice, StockSyncSupplier $supplier): float
    {
        return self::of(
            $newPrice,
            (float) $supplier->used_multiplier > 0 ? (float) $supplier->used_multiplier : self::DEFAULT_MULTIPLIER,
            (int) $supplier->used_round > 0 ? (int) $supplier->used_round : self::DEFAULT_ROUND,
        );
    }
}
