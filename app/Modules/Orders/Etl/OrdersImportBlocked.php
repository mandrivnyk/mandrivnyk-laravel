<?php

namespace App\Modules\Orders\Etl;

use RuntimeException;

/**
 * Thrown before anything is written when legacy holds a row the schema cannot
 * hold without inventing a fact (P-59). Carries legacy ids only — never a
 * value. Nothing is substituted: an order without a client does not exist,
 * and an item whose product or variant is not in the catalogue cannot point
 * at a `NOT NULL` foreign key.
 */
class OrdersImportBlocked extends RuntimeException
{
    /**
     * @param  array<int, int>  $ordersWithoutClient  shop_order.id
     * @param  array<int, int>  $unmappableRentalItems  shop_order_items.id of rental items
     * @param  array<int, int>  $unmappableSaleItems  shop_order_items.id of sale items
     * @param  array<int, int>  $badRentalQuantity  shop_order_items.id
     * @param  array<int, int>  $unknownChannel  shop_order.id
     */
    public function __construct(
        public readonly array $ordersWithoutClient,
        public readonly array $unmappableRentalItems,
        public readonly array $unmappableSaleItems,
        public readonly array $badRentalQuantity,
        public readonly array $unknownChannel,
    ) {
        parent::__construct(sprintf(
            'P-59: import blocked, nothing written. Orders without a client: %d; rental items without a catalogue product/variant: %d; '
            .'sale items without a catalogue product/variant: %d; rental rows with a non-positive or fractional quantity: %d; orders with an unknown sales channel: %d.',
            count($ordersWithoutClient), count($unmappableRentalItems), count($unmappableSaleItems),
            count($badRentalQuantity), count($unknownChannel),
        ));
    }
}
