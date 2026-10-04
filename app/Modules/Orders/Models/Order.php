<?php

namespace App\Modules\Orders\Models;

use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\DiscountReason;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Rental\Models\Location;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * docs/architecture/order-schema.md, "orders" (P-50).
 *
 * No customer relation: `customer_id` has no table behind it yet.
 *
 * P-98: `number` is what the client reads (shown through the format of P-93);
 * `id` is a surrogate key and `legacy_id` is the name in legacy. Three numbers.
 *
 * P-83: `status` is set when an order is created (ETL, fixtures) and changed
 * only by {@see TransitionOrder}, which writes the event in the same
 * transaction. Saving an existing order with a dirty `status` from anywhere
 * else throws. This covers the model (`update`, `save`, `forceFill`); a raw
 * query-builder `update` never reaches model events and is not covered.
 */
#[Fillable([
    'site', 'customer_id', 'status', 'channel', 'pickup_location_id', 'return_location_id',
    'currency', 'total_amount', 'discount_amount', 'discount_reason', 'shipping_amount',
    'delivery_method', 'delivery_city', 'delivery_branch_name', 'delivery_branch_address', 'delivery_address',
    'comment', 'legacy_id', 'number',
])]
class Order extends Model
{
    /**
     * P-98: legacy numbers end at 2047 (measured 2026-10-04); our own orders
     * carry the same numbering on, from here.
     */
    public const FIRST_OWN_NUMBER = 2048;

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            $order->number ??= self::nextNumber();
        });

        static::updating(function (Order $order): void {
            if ($order->isDirty('status') && ! TransitionOrder::isOpenFor($order)) {
                throw new LogicException('Order status changes only through '.TransitionOrder::class.' (P-83).');
            }
        });
    }

    /** The next free number: after the largest present, never below {@see FIRST_OWN_NUMBER}. */
    public static function nextNumber(): int
    {
        return max(self::FIRST_OWN_NUMBER, (int) static::query()->lockForUpdate()->max('number') + 1);
    }

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'status' => OrderStatus::class,
            'channel' => OrderChannel::class,
            'discount_reason' => DiscountReason::class,
            'delivery_method' => DeliveryMethod::class,
            'total_amount' => 'decimal:4',
            'discount_amount' => 'decimal:4',
            'shipping_amount' => 'decimal:4',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class);
    }

    public function pickupLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'pickup_location_id');
    }

    public function returnLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'return_location_id');
    }
}
