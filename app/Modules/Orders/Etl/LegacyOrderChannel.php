<?php

namespace App\Modules\Orders\Etl;

use App\Modules\Orders\Enums\OrderChannel;

/**
 * Legacy has no `channel`; it has `shop_order_params.sales_channel`, which
 * Shop-Script fills with `storefront:<host>` for a checkout and `backend:`
 * for an order a manager typed in (measured 2026-10-02: 1 672 and 35 of the
 * 1 707 in-scope orders).
 *
 * `storefront:*` -> `site` is certain. `backend:` -> `phone` is a
 * PROVISIONAL choice: legacy cannot tell a phone call from a walk-in, and
 * the schema has both. It lives in this one place so that the owner's
 * answer changes one line, and a re-run (upsert) rewrites the 35 orders.
 * Anything else is not guessed: the import stops (OrdersImportBlocked).
 */
final class LegacyOrderChannel
{
    public static function fromSalesChannel(?string $salesChannel): ?OrderChannel
    {
        if ($salesChannel === null) {
            return null;
        }
        if (str_starts_with($salesChannel, 'storefront:')) {
            return OrderChannel::Site;
        }
        if (str_starts_with($salesChannel, 'backend:')) {
            return OrderChannel::Phone;
        }

        return null;
    }
}
