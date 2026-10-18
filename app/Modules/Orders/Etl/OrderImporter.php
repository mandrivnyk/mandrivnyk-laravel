<?php

namespace App\Modules\Orders\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Legacy\Etl\VanishedFromSource;
use App\Modules\Customers\Models\ClientLegacyLink;
use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\LocationRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\Location;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `orders:import` — P-59, docs/tasks/P-59-orders-etl.md.
 *
 * Idempotent: every write finds its row by `legacy_id` (order =
 * `shop_order.id`, item = `shop_order_items.id`, booking =
 * `shop_prokat_order_items.id`) and updates it, so a second run changes
 * nothing. The not yet corrected creation event is found by
 * (order, `type = create`, no `legacy_id`). Rows that legacy no longer selects are counted
 * (`stale*`) and left alone, as in P-55. P-331: left alone, but no longer silent: they are also
 * named by `legacy_id` (`stale*Ids`) and the command ends red while any exists. An order holds money
 * and history, so the importer never removes one; removing is the owner's word, see
 * {@see VanishedFromSource}.
 *
 * Rules, each from the card:
 *  - every order is `returned`: legacy status carries one bit, "transferred
 *    or not" (order-schema.md); `deleted`/`refunded` are not selected;
 *  - the deposit is `null` (unknown) when legacy says 0 ("inherit the
 *    default") or the row is V1; only a non-zero V2 value is a number;
 *  - the item price is legacy's own: the service line is gone from a
 *    finished order, nothing is reconstructed;
 *  - `discount_amount` is the legacy figure, `discount_reason` stays null;
 *  - one location: both ends of every booking point at the sole
 *    `customer` location; the orders' own location columns stay null;
 *  - events (P-63): every `shop_order_log` row with a non-empty `action_id`
 *    is one event, found by `legacy_id` (= the log row id). The rows with an
 *    empty `action_id` are Shop-Script's record of a sent letter and are not
 *    transferred. A transition exists only when the legacy states differ and
 *    neither is `deleted` (`LegacyOrderStates`). `actor_id` is always empty;
 *    `legacy_actor_id` is the `wa_contact.id` of an employee
 *    (`wa_contact.is_user`) and empty for a client. The creation event P-59
 *    wrote (one per order, `returned`) is corrected in place, never
 *    duplicated: it gets the `legacy_id` of its `create` row, `type = create`
 *    and `request`; its time stays the order's own `create_datetime`.
 *    Where a row came from is `legacy_id IS NOT NULL` and nothing else: no
 *    origin word is written into `note` (P-75).
 *
 * Delivery (P-273): `shipping_name`, `shipping_address.city` and
 * `shipping_address.street` of `shop_order_params` become `delivery_method`
 * (explicit map `LegacyDeliveryMethod`, an unknown spelling stops the run),
 * `delivery_city` and `delivery_address`. Missing or empty = null, never a
 * default. `shipping_address.vddlennya-5` is NOT read: a key with a mangled
 * name is not a mapping this card was given; own orders are never touched
 * (the loop only sees legacy orders).
 *
 * Before the first write the whole input is checked (`preflight`): an order
 * without a client, a rental row with a non-positive or fractional quantity
 * or an order with an unknown sales channel stops the run with the legacy
 * ids (`OrdersImportBlocked`) and nothing is written.
 *
 * An item whose product or variant is not in our catalogue does NOT stop the
 * run (owner's decision 2026-10-02, order-schema.md): it is written with
 * empty catalogue keys (item: product and variant; its booking: product) and
 * counted in the summary. `name_snapshot` is then the only trace, so it is
 * always filled. An item is "unlinked" when the product is unknown, the
 * variant is unknown, or the variant belongs to another product: both keys
 * are then empty, never one half of a contradiction.
 */
class OrderImporter
{
    public function __construct(private readonly LegacyOrderSource $legacy) {}

    public function import(): OrderImportSummary
    {
        $summary = new OrderImportSummary;

        $orders = $this->legacy->orders();
        $itemsByOrder = $this->legacy->items()->groupBy('order_id');
        $events = $this->legacy->events();
        $deliveries = $this->legacy->deliveries()->keyBy(fn ($d) => (int) $d->order_id);

        $clients = ClientLegacyLink::where('source', ClientSource::Prokat->value)->pluck('client_id', 'legacy_contact_id');
        $products = CatalogueProduct::whereNotNull('legacy_id')->pluck('id', 'legacy_id');
        $variants = CatalogueProductVariant::whereNotNull('legacy_id')->get(['id', 'legacy_id', 'catalogue_product_id'])->keyBy('legacy_id');

        $this->preflight($orders, $itemsByOrder, $clients, $events, $deliveries);
        $locationId = $this->soleCustomerLocationId();

        DB::transaction(function () use ($summary, $orders, $events, $itemsByOrder, $clients, $products, $variants, $locationId, $deliveries) {
            $existingOrders = Order::whereNotNull('legacy_id')->get()->keyBy('legacy_id');
            $existingItems = OrderItem::whereNotNull('legacy_id')->get()->keyBy('legacy_id');
            $existingBookings = RentalBooking::whereNotNull('legacy_id')->get()->keyBy('legacy_id');
            $existingEvents = OrderEvent::whereNotNull('legacy_id')->get()->keyBy('legacy_id');
            $uncorrectedCreations = OrderEvent::where('type', OrderEventType::Create->value)->whereNull('legacy_id')->get()->keyBy('order_id');

            $appOrderIds = [];
            $seenOrders = $seenItems = $seenBookings = $withoutCatalogueOrders = [];

            foreach ($orders as $row) {
                $channel = LegacyOrderChannel::fromSalesChannel($row->sales_channel);
                $order = $existingOrders[(int) $row->id] ?? new Order;
                $order->forceFill([
                    'site' => 'prokat',
                    'customer_id' => (int) $clients[(int) $row->contact_id],
                    'status' => OrderStatus::Returned,
                    'channel' => $channel,
                    'pickup_location_id' => null,
                    'return_location_id' => null,
                    'currency' => $row->currency,
                    'total_amount' => $row->total,
                    'discount_amount' => $row->discount,
                    'discount_reason' => null,
                    'shipping_amount' => $row->shipping,
                    'comment' => $row->comment,
                    ...$this->delivery($deliveries[(int) $row->id] ?? null, $summary),
                    'legacy_id' => (int) $row->id,
                    'number' => (int) $row->id,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at ?? $row->created_at,
                ]);
                $this->tally($order, $summary->ordersCreated, $summary->ordersUpdated, $summary->ordersUnchanged);
                $seenOrders[(int) $row->id] = true;
                $appOrderIds[(int) $row->id] = $order->id;

                foreach ($itemsByOrder[(int) $row->id] ?? [] as $item) {
                    $keys = self::catalogueKeys($item, $products, $variants);
                    $bookingId = null;

                    if ($item->rental_id !== null) {
                        $booking = $existingBookings[(int) $item->rental_id] ?? new RentalBooking;
                        $booking->forceFill([
                            'order_id' => $order->id,
                            'catalogue_product_id' => $keys['product'],
                            'quantity' => (int) $item->rental_quantity,
                            'date_from' => $item->date_from,
                            'date_to' => $item->date_to,
                            'billed_days' => (int) $item->total_days,
                            'is_weekend' => (bool) $item->weekend,
                            'unit_price' => $item->rental_price,
                            'total_price' => bcmul((string) $item->rental_price, (string) $item->rental_quantity, 4),
                            'deposit_amount' => $this->deposit($item),
                            'status' => BookingStatus::Returned,
                            'channel' => $channel->value,
                            'pickup_location_id' => $locationId,
                            'return_location_id' => $locationId,
                            'legacy_id' => (int) $item->rental_id,
                            'created_at' => $item->rental_created_at,
                            'updated_at' => $item->rental_created_at,
                        ]);
                        $this->tally($booking, $summary->bookingsCreated, $summary->bookingsUpdated, $summary->bookingsUnchanged);
                        $seenBookings[(int) $item->rental_id] = true;
                        $bookingId = $booking->id;
                    }

                    $orderItem = $existingItems[(int) $item->item_id] ?? new OrderItem;
                    $orderItem->forceFill([
                        'order_id' => $order->id,
                        'catalogue_product_id' => $keys['product'],
                        'catalogue_product_variant_id' => $keys['variant'],
                        'rental_booking_id' => $bookingId,
                        'kind' => $item->rental_id !== null ? OrderItemKind::Rental : OrderItemKind::Sale,
                        'name_snapshot' => $item->name,
                        'unit_price' => $item->price,
                        'quantity' => $item->quantity,
                        'total_price' => bcmul((string) $item->price, (string) $item->quantity, 4),
                        'legacy_id' => (int) $item->item_id,
                    ]);
                    $this->tally($orderItem, $summary->itemsCreated, $summary->itemsUpdated, $summary->itemsUnchanged);
                    $seenItems[(int) $item->item_id] = true;
                    if ($keys['product'] === null) {
                        $item->rental_id !== null ? $summary->itemsWithoutCatalogueRental++ : $summary->itemsWithoutCatalogueSale++;
                        $withoutCatalogueOrders[(int) $row->id] = true;
                    }
                }
            }

            $createdAt = $orders->pluck('created_at', 'id');
            $seenEvents = [];
            foreach ($events as $log) {
                $isCreate = $log->action_id === OrderEventType::Create->value;
                $transition = LegacyOrderStates::transition((string) $log->before_state_id, (string) $log->after_state_id);
                $orderId = $appOrderIds[(int) $log->order_id];

                $event = $existingEvents[(int) $log->id] ?? ($isCreate ? ($uncorrectedCreations[$orderId] ?? null) : null) ?? new OrderEvent;
                $wasUncorrected = $event->exists && $event->legacy_id === null;
                $event->forceFill([
                    'order_id' => $orderId,
                    'type' => OrderEventType::from($log->action_id),
                    'actor_id' => null,
                    'legacy_actor_id' => $log->is_staff ? (int) $log->contact_id : null,
                    'from_status' => $transition[0] ?? null,
                    'to_status' => $transition[1] ?? null,
                    'occurred_at' => $isCreate ? $createdAt[(int) $log->order_id] : $log->datetime,
                    'note' => ($log->text === null || $log->text === '') ? null : $log->text,
                    'legacy_id' => (int) $log->id,
                ]);
                $this->tally($event, $summary->eventsCreated, $summary->eventsUpdated, $summary->eventsUnchanged);
                $seenEvents[(int) $log->id] = true;
                $wasUncorrected && $summary->creationEventsCorrected++;
                $transition === null ? $summary->eventsWithoutTransition++ : $summary->eventsWithTransition++;
                $log->is_staff && $summary->eventsWithLegacyActor++;
            }
            $summary->staleEventIds = VanishedFromSource::ids($existingEvents->keys(), array_keys($seenEvents));
            $summary->staleEvents = count($summary->staleEventIds);

            $summary->ordersWithoutCatalogueItems = count($withoutCatalogueOrders);
            $summary->staleOrderIds = VanishedFromSource::ids($existingOrders->keys(), array_keys($seenOrders));
            $summary->staleItemIds = VanishedFromSource::ids($existingItems->keys(), array_keys($seenItems));
            $summary->staleBookingIds = VanishedFromSource::ids($existingBookings->keys(), array_keys($seenBookings));
            $summary->staleOrders = count($summary->staleOrderIds);
            $summary->staleItems = count($summary->staleItemIds);
            $summary->staleBookings = count($summary->staleBookingIds);
        });

        return $summary;
    }

    /**
     * P-273: the three delivery columns of a migrated order. A missing or empty
     * legacy value is `null` = unknown ("not recorded"), never pickup and never
     * a default. The branch columns are deliberately not touched here (see
     * orders:import, `shipping_address.vddlennya-5`). Values are copied as
     * legacy holds them, edge spaces included, so that the reconciliation can
     * compare them byte for byte.
     *
     * @return array{delivery_method: ?\App\Modules\Orders\Enums\DeliveryMethod, delivery_city: ?string, delivery_address: ?string}
     */
    private function delivery(?object $d, OrderImportSummary $summary): array
    {
        $filled = fn (?string $v): ?string => ($v === null || $v === '') ? null : $v;
        $method = $d === null || $d->shipping_name === null ? null : LegacyDeliveryMethod::fromShippingName($d->shipping_name);
        $city = $filled($d->city ?? null);
        $street = $filled($d->street ?? null);
        $method === null || $summary->deliveryMethodSet++;
        $city === null || $summary->deliveryCitySet++;
        $street === null || $summary->deliveryAddressSet++;

        return ['delivery_method' => $method, 'delivery_city' => $city, 'delivery_address' => $street];
    }

    /**
     * `null` = unknown. Legacy 0 means "inherit the default" and V1 rows never
     * stored a deposit; neither says "no deposit was taken" (ADR 0014), so
     * neither may become 0.
     */
    private function deposit(object $item): ?string
    {
        if ($item->is_v1 || bccomp((string) $item->deposit_price, '0', 4) === 0) {
            return null;
        }

        return bcadd((string) $item->deposit_price, '0', 2);
    }

    /** Saves and counts the outcome; one place so the three counters cannot drift apart. */
    private function tally(Model $model, int &$created, int &$updated, int &$unchanged): void
    {
        $isNew = ! $model->exists;
        $model->save();

        if ($isNew) {
            $created++;
        } elseif ($model->wasChanged()) {
            $updated++;
        } else {
            $unchanged++;
        }
    }

    /**
     * Both keys or neither: a product that exists next to a variant that does
     * not (or belongs elsewhere) would be half of a contradiction.
     *
     * @return array{product: ?int, variant: ?int}
     */
    public static function catalogueKeys(object $item, $products, $variants): array
    {
        $variant = $variants[(int) $item->sku_id] ?? null;
        $productId = $products[(int) $item->product_id] ?? null;

        if ($productId === null || $variant === null || (int) $variant->catalogue_product_id !== (int) $productId) {
            return ['product' => null, 'variant' => null];
        }

        return ['product' => (int) $productId, 'variant' => (int) $variant->id];
    }

    private function preflight($orders, $itemsByOrder, $clients, $events, $deliveries): void
    {
        $noClient = $badQuantity = $unknownChannel = [];

        foreach ($orders as $row) {
            if ($row->contact_id === null || ! isset($clients[(int) $row->contact_id])) {
                $noClient[] = (int) $row->id;
            }
            if (LegacyOrderChannel::fromSalesChannel($row->sales_channel) === null) {
                $unknownChannel[] = (int) $row->id;
            }
            foreach ($itemsByOrder[(int) $row->id] ?? [] as $item) {
                if ($item->rental_id !== null && (bccomp((string) $item->rental_quantity, '1', 3) < 0 || fmod((float) $item->rental_quantity, 1.0) !== 0.0)) {
                    $badQuantity[] = (int) $item->item_id;
                }
            }
        }

        $badEvents = [];
        $creates = [];
        foreach ($events as $log) {
            $type = OrderEventType::tryFrom((string) $log->action_id);
            $before = (string) $log->before_state_id;
            $after = (string) $log->after_state_id;
            $bad = $type === null
                || ! LegacyOrderStates::isKnown($before) || ! LegacyOrderStates::isKnown($after)
                || ($log->text !== null && mb_strlen($log->text) > 255)
                || ($type === OrderEventType::Create && LegacyOrderStates::transition($before, $after) !== [null, OrderStatus::Request]);
            if ($bad) {
                $badEvents[] = (int) $log->id;
            }
            if ($type === OrderEventType::Create) {
                $creates[(int) $log->order_id] = ($creates[(int) $log->order_id] ?? 0) + 1;
            }
        }
        $withoutOneCreate = $orders->pluck('id')->map(fn ($id) => (int) $id)->filter(fn ($id) => ($creates[$id] ?? 0) !== 1)->values()->all();

        $unknownDelivery = [];
        foreach ($deliveries as $d) {
            if ($d->shipping_name !== null && LegacyDeliveryMethod::fromShippingName($d->shipping_name) === null) {
                $unknownDelivery[$d->shipping_name][] = (int) $d->order_id;
            }
        }

        if ($noClient || $badQuantity || $unknownChannel || $badEvents || $withoutOneCreate || $unknownDelivery) {
            throw new OrdersImportBlocked($noClient, $badQuantity, $unknownChannel, $badEvents, $withoutOneCreate, $unknownDelivery);
        }
    }

    private function soleCustomerLocationId(): int
    {
        $ids = Location::where('role', LocationRole::Customer->value)->pluck('id');
        if ($ids->count() !== 1) {
            throw new RuntimeException("P-59: expected exactly one `customer` location, found {$ids->count()}. Historical bookings point at the only point of issue that ever existed; with several, the choice is not ours.");
        }

        return (int) $ids->first();
    }
}
