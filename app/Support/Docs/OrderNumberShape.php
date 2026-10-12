<?php

namespace App\Support\Docs;

use App\Modules\Rental\Models\RentalShopSetting;

/**
 * P-256: what an order number looks like in text, taken from the shop setting
 * `order_number_format` (`M-{$order.id}-X` in a test, `#100{$order.id}` by default),
 * so that rule 27 does not read it as a card ID. Head and suffix are never written here.
 */
final class OrderNumberShape
{
    /** The format as stored; read only (the settings row is not created), the built-in default when it cannot be read. */
    public static function formatFromSettings(): string
    {
        try {
            $stored = RentalShopSetting::query()->orderBy('id')->value('order_number_format');
        } catch (\Throwable) {
            $stored = null;
        }

        return is_string($stored) && $stored !== '' ? $stored : RentalShopSetting::DEFAULTS['order_number_format'];
    }

    /** Regex of one order number, or null when the format has no placeholder or no head and suffix to tell it by. */
    public static function pattern(?string $format): ?string
    {
        $parts = explode(RentalShopSetting::ORDER_ID_PLACEHOLDER, $format ?? RentalShopSetting::DEFAULTS['order_number_format'], 2);
        if (count($parts) !== 2 || ($parts[0] === '' && $parts[1] === '')) {
            return null;
        }

        return '/(?<![A-Za-z0-9])'.preg_quote($parts[0], '/').'\d{1,18}'.preg_quote($parts[1], '/').'(?![A-Za-z0-9])/u';
    }
}
