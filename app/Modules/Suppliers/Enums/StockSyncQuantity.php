<?php

namespace App\Modules\Suppliers\Enums;

/**
 * P-485: how the quantity column is read - the legacy's `QUANTITY_NUMBER|FLAG|CONSTANT` (policy class,
 * lines 29-31): a number as it stands, a flag ("+"/"-" means there is or is not stock), or a constant from
 * the profile's `default_quantity`.
 *
 * P-661 adds a FOURTH, which the legacy does not have: a column whose availability is written in WORDS,
 * two phrases and both of them non-empty - «В наявності» / «Немає в наявності» (theclimb.com.ua). The
 * flag mode reads such a column as «there is» on BOTH lines, because all it knows is empty against
 * non-empty; the number mode reads 0 on both, because neither phrase is a number. So the mode that is
 * needed is one that asks WHICH phrase: the profile names the phrases that mean «there is», and
 * everything else - the other phrase included - is none.
 */
enum StockSyncQuantity: string
{
    case Number = 'number';
    case Flag = 'flag';
    case Constant = 'constant';
    case Marker = 'marker';
}
