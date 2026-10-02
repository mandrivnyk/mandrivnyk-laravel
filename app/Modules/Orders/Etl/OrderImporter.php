<?php

namespace App\Modules\Orders\Etl;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Customers\Models\ClientLegacyLink;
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
 * nothing. The creation event is found by (order, no actor, note
 * `legacy_import`). Rows that legacy no longer selects are counted
 * (`stale*`) and left alone, as in P-55.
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
 *  - one event per order, no actor, dated by legacy, no invented
 *    intermediate states.
 *
 * Before the first write the whole input is checked (`preflight`): an order
 * without a client, or an item whose product/variant is not in the
 * catalogue, stops the run with the legacy ids (`OrdersImportBlocked`)
 * and nothing is written. No row is skipped, nulled or substituted.
 */
class OrderImporter
{
    public const EVENT_NOTE = 'legacy_import';

    public function __construct(private readonly LegacyOrderSource $legacy) {}

    public function import(): OrderImportSummary
    {
        $summary = new OrderImportSummary;

        $orders = $this->legacy->orders();
        $itemsByOrder = $this->legacy->items()->groupBy('order_id');

        $clients = ClientLegacyLink::where('source', ClientSource::Prokat->value)->pluck('client_id', 'legacy_contact_id');
        $products = CatalogueProduct::whereNotNull('legacy_id')->pluck('id', 'legacy_id');
        $variants = CatalogueProductVariant::whereNotNull('legacy_id')->get(['id', 'legacy_id', 'catalogue_product_id'])->keyBy('legacy_id');

        $this->preflight($orders, $itemsByOrder, $clients, $products, $variants);
        $locationId = $this->soleCustomerLocationId();

        DB::transaction(function () use ($summary, $orders, $itemsByOrder, $clients, $products, $variants, $locationId) {
            $existingOrders = Order::whereNotNull('legacy_id')->get()->keyBy('legacy_id');
            $existingItems = OrderItem::whereNotNull('legacy_id')->get()->keyBy('legacy_id');
            $existingBookings = RentalBooking::whereNotNull('legacy_id')->get()->keyBy('legacy_id');
            $existingEvents = OrderEvent::whereNull('actor_id')->where('note', self::EVENT_NOTE)->get()->keyBy('order_id');

            $seenOrders = $seenItems = $seenBookings = [];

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
                    'legacy_id' => (int) $row->id,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at ?? $row->created_at,
                ]);
                $this->tally($order, $summary->ordersCreated, $summary->ordersUpdated, $summary->ordersUnchanged);
                $seenOrders[(int) $row->id] = true;

                $event = $existingEvents[$order->id] ?? new OrderEvent;
                $event->forceFill([
                    'order_id' => $order->id,
                    'actor_id' => null,
                    'from_status' => null,
                    'to_status' => OrderStatus::Returned,
                    'occurred_at' => $row->created_at,
                    'note' => self::EVENT_NOTE,
                ]);
                $this->tally($event, $summary->eventsCreated, $summary->eventsUpdated, $summary->eventsUnchanged);

                foreach ($itemsByOrder[(int) $row->id] ?? [] as $item) {
                    $variant = $variants[(int) $item->sku_id];
                    $bookingId = null;

                    if ($item->rental_id !== null) {
                        $booking = $existingBookings[(int) $item->rental_id] ?? new RentalBooking;
                        $booking->forceFill([
                            'order_id' => $order->id,
                            'catalogue_product_id' => $products[(int) $item->product_id],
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
                        'catalogue_product_id' => $products[(int) $item->product_id],
                        'catalogue_product_variant_id' => $variant->id,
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
                }
            }

            $summary->staleOrders = $existingOrders->keys()->diff(array_keys($seenOrders))->count();
            $summary->staleItems = $existingItems->keys()->diff(array_keys($seenItems))->count();
            $summary->staleBookings = $existingBookings->keys()->diff(array_keys($seenBookings))->count();
        });

        return $summary;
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

    private function preflight($orders, $itemsByOrder, $clients, $products, $variants): void
    {
        $noClient = $unmappableRental = $unmappableSale = $badQuantity = $unknownChannel = [];

        foreach ($orders as $row) {
            if ($row->contact_id === null || ! isset($clients[(int) $row->contact_id])) {
                $noClient[] = (int) $row->id;
            }
            if (LegacyOrderChannel::fromSalesChannel($row->sales_channel) === null) {
                $unknownChannel[] = (int) $row->id;
            }
            foreach ($itemsByOrder[(int) $row->id] ?? [] as $item) {
                $variant = $variants[(int) $item->sku_id] ?? null;
                $productId = $products[(int) $item->product_id] ?? null;
                $mappable = $productId !== null && $variant !== null && (int) $variant->catalogue_product_id === (int) $productId;
                if (! $mappable) {
                    $item->rental_id !== null ? $unmappableRental[] = (int) $item->item_id : $unmappableSale[] = (int) $item->item_id;
                }
                if ($item->rental_id !== null && (bccomp((string) $item->rental_quantity, '1', 3) < 0 || fmod((float) $item->rental_quantity, 1.0) !== 0.0)) {
                    $badQuantity[] = (int) $item->item_id;
                }
            }
        }

        if ($noClient || $unmappableRental || $unmappableSale || $badQuantity || $unknownChannel) {
            throw new OrdersImportBlocked($noClient, $unmappableRental, $unmappableSale, $badQuantity, $unknownChannel);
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
