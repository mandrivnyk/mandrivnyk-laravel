<?php

namespace App\Modules\Rental\Enums;

/** P-196: the ground of a refund. Stored as `varchar(16)`, never an `enum` (P-35). */
enum RefundReason: string
{
    case Cancellation = 'cancellation';
    case Replacement = 'replacement';
}
