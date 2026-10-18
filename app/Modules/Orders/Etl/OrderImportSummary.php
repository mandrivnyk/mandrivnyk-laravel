<?php

namespace App\Modules\Orders\Etl;

/** Counters of one `orders:import` run (P-59). */
class OrderImportSummary
{
    public int $ordersCreated = 0;

    public int $ordersUpdated = 0;

    public int $ordersUnchanged = 0;

    public int $itemsCreated = 0;

    public int $itemsUpdated = 0;

    public int $itemsUnchanged = 0;

    public int $bookingsCreated = 0;

    public int $bookingsUpdated = 0;

    public int $bookingsUnchanged = 0;

    public int $eventsCreated = 0;

    public int $eventsUpdated = 0;

    public int $eventsUnchanged = 0;

    /** P-63: the P-59 creation events that got their `legacy_id`, `type` and `request` in place (counted inside eventsUpdated). */
    public int $creationEventsCorrected = 0;

    public int $eventsWithTransition = 0;

    public int $eventsWithoutTransition = 0;

    public int $eventsWithLegacyActor = 0;

    public int $staleEvents = 0;

    /** Items written with empty catalogue keys (product/variant not in our catalogue), by kind; name_snapshot is their only trace. */
    public int $itemsWithoutCatalogueRental = 0;

    public int $itemsWithoutCatalogueSale = 0;

    public int $ordersWithoutCatalogueItems = 0;

    /** App orders/items/bookings carrying a legacy_id that is no longer in scope: counted, never deleted. */
    public int $staleOrders = 0;

    public int $staleItems = 0;

    public int $staleBookings = 0;

    /**
     * P-331: the same rows, named. shop_order.id / shop_order_items.id / shop_prokat_order_items.id /
     * shop_order_log.id of what our table holds and the source no longer selects.
     *
     * @var list<int>
     */
    public array $staleOrderIds = [];

    /** @var list<int> */
    public array $staleItemIds = [];

    /** @var list<int> */
    public array $staleBookingIds = [];

    /** @var list<int> */
    public array $staleEventIds = [];

    public function hasStale(): bool
    {
        return $this->staleOrders + $this->staleItems + $this->staleBookings + $this->staleEvents > 0;
    }

    /** P-273: migrated orders that got a delivery fact written (set, not "changed"); the rest stay empty = unknown. */
    public int $deliveryMethodSet = 0;

    public int $deliveryCitySet = 0;

    public int $deliveryAddressSet = 0;
}
