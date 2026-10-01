<?php

namespace App\Modules\Orders\Enums;

/** docs/architecture/order-schema.md, "orders": where the order came from. */
enum OrderChannel: string
{
    case Site = 'site';
    case Phone = 'phone';
    case WalkIn = 'walk_in';
}
