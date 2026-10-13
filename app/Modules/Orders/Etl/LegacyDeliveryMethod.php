<?php

namespace App\Modules\Orders\Etl;

use App\Modules\Orders\Enums\DeliveryMethod;

/**
 * P-273: legacy keeps the delivery method as the display name of a Shop-Script
 * shipping rate, in two languages, in `shop_order_params.shipping_name`.
 * Measured 2026-10-13 over all 2 047 orders: five spellings.
 *
 * The map is an explicit list, matched byte for byte (`===`). Never a guess
 * by substring: a spelling not listed here is `null` and the import stops
 * naming it (OrdersImportBlocked), it does not become pickup or anything else.
 *
 * Five spellings land in two of our values. `DeliveryMethod::Address` is not
 * reached by any of them: legacy had no delivery to an address, so that value
 * has no migrated order, and that is correct, not an omission.
 *
 * "Бесплатная доставка Новой Почтой" is the same method as the paid one. The
 * "free" part is a price, and legacy holds no price for it
 * (`shop_order.shipping` is 0 on every order), so nothing is written for it.
 */
final class LegacyDeliveryMethod
{
    public const MAP = [
        'Самовывоз' => DeliveryMethod::Pickup,
        'Самовивіз' => DeliveryMethod::Pickup,
        'Доставка Новой Почтой' => DeliveryMethod::NovaPoshtaBranch,
        'Доставка Новою Поштою' => DeliveryMethod::NovaPoshtaBranch,
        'Бесплатная доставка Новой Почтой' => DeliveryMethod::NovaPoshtaBranch,
    ];

    public static function fromShippingName(string $name): ?DeliveryMethod
    {
        return self::MAP[$name] ?? null;
    }
}
