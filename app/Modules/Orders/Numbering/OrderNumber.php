<?php

namespace App\Modules\Orders\Numbering;

use App\Modules\Rental\Models\RentalShopSetting;

/**
 * docs/tasks/P-93-shop-settings.md: the number of an order is a number in
 * `orders.number` (P-98: not `id`, not `legacy_id`); what the client reads (`#1002050`) is that number put
 * through the format from the settings. The prefix is never written to data.
 *
 * Search goes the other way: `2050`, `#1002050` and `1002050` all name the
 * same order, so a query yields every number it could mean.
 */
final class OrderNumber
{
    public static function format(?int $number, ?string $format = null): ?string
    {
        if ($number === null) {
            return null;
        }

        $format ??= RentalShopSetting::current()->order_number_format;

        if (! str_contains($format, RentalShopSetting::ORDER_ID_PLACEHOLDER)) {
            return (string) $number;
        }

        return str_replace(RentalShopSetting::ORDER_ID_PLACEHOLDER, (string) $number, $format);
    }

    /**
     * Numbers a search query may mean: as typed, and with the format's prefix
     * and suffix taken off (with or without the leading `#`). Empty when the
     * query is not a number at all.
     *
     * @return list<int>
     */
    public static function candidates(string $search, ?string $format = null): array
    {
        $query = trim($search);
        $format ??= RentalShopSetting::current()->order_number_format;

        $found = [];

        if (preg_match('/^#?(\d{1,18})$/', $query, $m) === 1) {
            $found[] = (int) $m[1];
        }

        $parts = explode(RentalShopSetting::ORDER_ID_PLACEHOLDER, $format, 2);
        if (count($parts) === 2) {
            [$prefix, $suffix] = $parts;
            foreach (array_unique([$prefix, ltrim($prefix, '#')]) as $head) {
                if ($head === '' && $suffix === '') {
                    continue;
                }
                $pattern = '/^'.preg_quote($head, '/').'(\d{1,18})'.preg_quote($suffix, '/').'$/iu';
                if (preg_match($pattern, $query, $m) === 1) {
                    $found[] = (int) $m[1];
                }
            }
        }

        return array_values(array_unique($found));
    }
}
