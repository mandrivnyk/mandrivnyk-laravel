<?php

namespace App\Modules\Suppliers\Enums;

/**
 * P-485: which column of the price list identifies a thing - the legacy's `MATCH_BARCODE|VENDOR_CODE`
 * (policy class, lines 22-23). The catalogue field it is compared with is a separate choice
 * ({@see StockSyncMatchTarget}), exactly as in the legacy.
 */
enum StockSyncMatchKey: string
{
    case Barcode = 'barcode';
    case VendorCode = 'vendor_code';
}
