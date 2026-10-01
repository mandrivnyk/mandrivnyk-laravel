<?php

namespace App\Modules\Orders\Enums;

/** docs/architecture/order-schema.md, addenda: the single ground of a discount. */
enum DiscountReason: string
{
    case Student = 'student';
    case Military = 'military';
    case Regular = 'regular';
    case Manual = 'manual';
}
