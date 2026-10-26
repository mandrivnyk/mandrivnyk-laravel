<?php

namespace App\Modules\Suppliers\PriceList;

use App\Modules\Suppliers\Enums\StockSyncRound;

/**
 * P-486: the supplier's rounding rule, carried over from `shopStocksyncUsedPolicy::roundNew()`. The
 * legacy says in its own words why it is ONE function: the import and the reconciliation must not
 * differ by ±1 грн, so they round in the same place.
 */
class PriceRounding
{
    /** @param  float  $price  already multiplied by the supplier's coefficient */
    public static function apply(float $price, StockSyncRound $mode, int $step = 1, int $decimals = 0): float
    {
        if ($price <= 0) {
            return 0.0;
        }
        $step = max(1, $step);

        return match ($mode) {
            StockSyncRound::Up => ceil($price / $step) * $step,
            StockSyncRound::Down => floor($price / $step) * $step,
            StockSyncRound::Nearest => round($price / $step) * $step,
            StockSyncRound::File => round($price, max(0, $decimals)),
        };
    }
}
