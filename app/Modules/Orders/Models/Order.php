<?php

namespace App\Modules\Orders\Models;

use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\DiscountReason;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Rental\Models\Location;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/architecture/order-schema.md, "orders" (P-50).
 *
 * No customer relation: `customer_id` has no table behind it yet.
 */
#[Fillable([
    'site', 'customer_id', 'status', 'channel', 'pickup_location_id', 'return_location_id',
    'currency', 'total_amount', 'discount_amount', 'discount_reason', 'shipping_amount',
    'delivery_method', 'delivery_city', 'delivery_branch_name', 'delivery_branch_address', 'delivery_address',
    'comment', 'legacy_id',
])]
class Order extends Model
{
    protected function casts(): array
    {
        return [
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
