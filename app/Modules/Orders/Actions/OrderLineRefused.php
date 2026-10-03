<?php

namespace App\Modules\Orders\Actions;

use InvalidArgumentException;

/**
 * P-87: a rental line the order cannot hold. Two causes, both named with the
 * product: it is not rented out (ADR 0024), or it has no price for the dates
 * (legacy `ProkatAdd` throws on `unit_price <= 0`). A zero line would read as
 * "rental is free", not as "no tariff".
 */
final class OrderLineRefused extends InvalidArgumentException
{
    public static function notRentable(string $productName): self
    {
        return new self("Товар «{$productName}» не здається в прокат: його не можна додати в замовлення.");
    }

    public static function noTariff(string $productName): self
    {
        return new self("Для товару «{$productName}» на вибраний строк не налаштовано тариф прокату.");
    }
}
