<?php

namespace App\Modules\Rental\Enums;

/** P-196: why a booking's sum changed. Stored as `varchar(16)`, never an `enum` (P-35). */
enum PriceChangeReason: string
{
    case Replacement = 'replacement';
    case Extension = 'extension';
}
