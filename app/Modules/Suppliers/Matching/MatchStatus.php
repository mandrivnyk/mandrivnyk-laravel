<?php

namespace App\Modules\Suppliers\Matching;

use App\Modules\Suppliers\Enums\StockSyncItemStatus;

/**
 * P-488: what happened to one row of the price list. The three the legacy had, and they live in
 * {@see StockSyncItemStatus} already (P-485) - this is only the reading of them:
 *
 * ```
 * matched     exactly one new variant carries that key
 * ambiguous   TWO OR MORE do - no ONE is picked; P-525: the runner then updates ALL of them (shared key)
 * unmatched   none does, or the row has no key at all
 * ```
 *
 * P-488's measured numbers say why this is not an error state: of our 399 new variants, 180 carry a
 * barcode and 197 an article, so a price list of barcodes reaches 45 % of them. Unmatched is the
 * EXPECTED and large case, and it has to be visible by name, not as a number in a corner.
 */
class MatchStatus
{
    public static function of(int $found): StockSyncItemStatus
    {
        return match (true) {
            $found === 1 => StockSyncItemStatus::Matched,
            $found > 1 => StockSyncItemStatus::Ambiguous,
            default => StockSyncItemStatus::Unmatched,
        };
    }
}
