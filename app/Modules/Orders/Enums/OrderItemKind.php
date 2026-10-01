<?php

namespace App\Modules\Orders\Enums;

/** docs/architecture/order-schema.md, "order_items": rental or sale (ADR 0024). */
enum OrderItemKind: string
{
    case Rental = 'rental';
    case Sale = 'sale';
}
