<?php

namespace App\Modules\Rental\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * docs/tasks/P-93-shop-settings.md: name, phone, working hours, sender e-mail
 * and order number format of the rental shop. One row. The price rules are
 * {@see RentalSetting}'s and are not here.
 */
#[Fillable([
    'name', 'phone', 'sender_email', 'hours_mode', 'hours_days', 'hours_from', 'hours_to', 'order_number_format',
])]
class RentalShopSetting extends Model
{
    public const HOURS_ALWAYS = 'always';

    public const HOURS_DAYS = 'days';

    /** The placeholder legacy used in the format; kept so the owner reads the same string. */
    public const ORDER_ID_PLACEHOLDER = '{$order.id}';

    /** ISO weekdays as the legacy settings stored them. */
    public const WEEKDAYS = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Нд'];

    /** Legacy values (measured 2026-10-03), used when the row is missing. */
    public const DEFAULTS = [
        'name' => 'Туристический прокат Mandrivnyk',
        'phone' => 'тел. 093 662 49 36',
        'sender_email' => 'shop@mandrivnyk.kiev.ua',
        'hours_mode' => self::HOURS_DAYS,
        'hours_days' => [1, 2, 3, 4, 5],
        'hours_from' => '10:00',
        'hours_to' => '19:00',
        'order_number_format' => '#100'.self::ORDER_ID_PLACEHOLDER,
    ];

    protected function casts(): array
    {
        return ['hours_days' => 'array'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => app(CurrentShopSetting::class)->forget());
        static::deleted(fn () => app(CurrentShopSetting::class)->forget());
    }

    /**
     * One read per request: the order list asks for the number format on
     * every row, and the query count of the list must not grow with rows (P-60).
     */
    public static function current(): self
    {
        return app(CurrentShopSetting::class)->get();
    }

    public static function fetch(): self
    {
        return static::query()->orderBy('id')->first() ?? static::create(self::DEFAULTS);
    }

    public function isAlwaysOpen(): bool
    {
        return $this->hours_mode === self::HOURS_ALWAYS;
    }
}
