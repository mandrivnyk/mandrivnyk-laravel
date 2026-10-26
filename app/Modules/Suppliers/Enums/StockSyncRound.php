<?php

namespace App\Modules\Suppliers\Enums;

/**
 * P-486: how a supplier's price is rounded - the legacy's `ROUND_FILE|NEAREST|UP|DOWN`
 * (`shopStocksyncUsedPolicy`, lines 21-24). `File` is the default and means «as in the file»: only the
 * decimals are cut, because the price in the stock file is the one that wins.
 *
 * The legacy keeps this inside the profile's `column_map` so as not to touch its schema; ours has the
 * same place for the same reason (P-485 carried the column over as it was).
 */
enum StockSyncRound: string
{
    case File = 'file';
    case Nearest = 'nearest';
    case Up = 'up';
    case Down = 'down';
}
