<?php

namespace App\Modules\Suppliers\Enums;

/**
 * P-485: how the quantity column is read - the legacy's `QUANTITY_NUMBER|FLAG|CONSTANT` (policy class,
 * lines 29-31): a number as it stands, a flag ("+"/"-" means there is or is not stock), or a constant from
 * the profile's `default_quantity`.
 */
enum StockSyncQuantity: string
{
    case Number = 'number';
    case Flag = 'flag';
    case Constant = 'constant';
}
