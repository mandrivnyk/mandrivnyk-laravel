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

    /** P-269: the words the edit form and the journal use; the card has the same (EditOrderDeliveryTest pins them together). */
    public function label(): string
    {
        return match ($this) {
            self::Pickup => 'Самовивіз',
            self::NovaPoshtaBranch => 'Відділення Нової Пошти',
            self::Address => 'Адресна доставка',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_combine(array_column(self::cases(), 'value'), array_map(fn (self $m): string => $m->label(), self::cases()));
    }
}
