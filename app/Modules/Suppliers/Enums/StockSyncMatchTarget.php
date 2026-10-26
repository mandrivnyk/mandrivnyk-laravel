<?php

namespace App\Modules\Suppliers\Enums;

/**
 * P-485: the catalogue field the price list's key is compared with - the legacy's
 * `MATCH_TARGET_SCANBARCODE|SKU` (policy class, lines 25-27). The names are the legacy's own; which of our
 * variant columns each one reads is P-488's business (matching), not this card's.
 */
enum StockSyncMatchTarget: string
{
    case ScanBarcode = 'scanbarcode';
    case Sku = 'sku';
}
