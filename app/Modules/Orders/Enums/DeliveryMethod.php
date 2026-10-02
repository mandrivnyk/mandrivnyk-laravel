<?php

namespace App\Modules\Orders\Enums;

/**
 * docs/architecture/order-schema.md, "Доставка": how the order reaches the
 * client. An empty value is not a case: it means "not recorded", never pickup.
 */
enum DeliveryMethod: string
{
    case Pickup = 'pickup';
    case NovaPoshtaBranch = 'nova_poshta';
    case Address = 'address';
}
