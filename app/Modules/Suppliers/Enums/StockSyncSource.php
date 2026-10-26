<?php

namespace App\Modules\Suppliers\Enums;

/**
 * P-485: where a supplier's price list comes from - the legacy's `shopStocksyncSupplierPolicy::SOURCE_*`
 * (lib/classes/shopStocksyncSupplierPolicy.class.php:14-16). A closed set there, a closed set here: the
 * project writes no `enum` columns (CLAUDE.md), so the column is `varchar(16)` and this is the gate.
 */
enum StockSyncSource: string
{
    case Upload = 'upload';
    case Folder = 'folder';
    case Url = 'url';
}
