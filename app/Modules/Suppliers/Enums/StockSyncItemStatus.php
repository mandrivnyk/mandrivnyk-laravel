<?php

namespace App\Modules\Suppliers\Enums;

/**
 * P-485: what became of one parsed row - the legacy's `status` column on `shop_stocksync_item`
 * ('unmatched' by default; 'matched', 'ambiguous' and 'invalid' are the other three the plugin writes).
 */
enum StockSyncItemStatus: string
{
    case Unmatched = 'unmatched';
    case Matched = 'matched';
    case Ambiguous = 'ambiguous';
    case Invalid = 'invalid';

    /**
     * P-517, ours (not the legacy's): a variant of the supplier's brands that an application zeroed because the
     * price list no longer has it. It is not a row of the file, so none of the four words above is true of it.
     */
    case Zeroed = 'zeroed';
}
