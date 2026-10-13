<?php

namespace App\Modules\Orders\Etl;

use RuntimeException;

/**
 * Thrown before anything is written when legacy holds a row the schema cannot
 * hold without inventing a fact (P-59). Carries legacy ids only — never a
 * value. Nothing is substituted: an order without a client does not exist; a
 * rental quantity that is not a positive whole number has no booking to
 * become; a sales channel we cannot name would be a guess. (An item that
 * names a product missing from the catalogue is NOT here any more: since the
 * owner's decision of 2026-10-02 it is imported with empty keys and counted.)
 */
class OrdersImportBlocked extends RuntimeException
{
    /**
     * @param  array<int, int>  $ordersWithoutClient  shop_order.id
     * @param  array<int, int>  $badRentalQuantity  shop_order_items.id
     * @param  array<int, int>  $unknownChannel  shop_order.id
     * @param  array<int, int>  $badEvents  shop_order_log.id: unknown action or state, text over 255, or a `create` that is not `'' -> new` (P-63)
     * @param  array<int, int>  $ordersWithoutOneCreate  shop_order.id whose `create` rows are not exactly one (P-63)
     * @param  array<string, array<int, int>>  $unknownDelivery  shipping_name spelling -> shop_order.id: a delivery method not in LegacyDeliveryMethod::MAP (P-273); the spelling is a rate name, not personal data
     */
    public function __construct(
        public readonly array $ordersWithoutClient,
        public readonly array $badRentalQuantity,
        public readonly array $unknownChannel,
        public readonly array $badEvents = [],
        public readonly array $ordersWithoutOneCreate = [],
        public readonly array $unknownDelivery = [],
    ) {
        parent::__construct(sprintf(
            'P-59: import blocked, nothing written. Orders without a client: %d; '
            .'rental rows with a non-positive or fractional quantity: %d; orders with an unknown sales channel: %d; '
            .'log rows the event schema cannot hold: %d; orders without exactly one create row: %d; '
            .'delivery methods outside the map: %d.',
            count($ordersWithoutClient), count($badRentalQuantity), count($unknownChannel),
            count($badEvents), count($ordersWithoutOneCreate), count($unknownDelivery),
        ));
    }
}
