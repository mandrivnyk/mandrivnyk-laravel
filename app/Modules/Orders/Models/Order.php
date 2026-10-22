<?php

namespace App\Modules\Orders\Models;

use App\Modules\Customers\Models\Client;
use App\Modules\Orders\Actions\TransitionOrder;
use App\Modules\Orders\Enums\DeliveryMethod;
use App\Modules\Orders\Enums\DiscountReason;
use App\Modules\Orders\Enums\OrderChannel;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Rental\Models\Deposit;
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
 * P-100: an order of ours has no `number` until the cutover. Legacy is still
 * the system of record and issues numbers now (ADR 0029); a number is a
 * promise to the client, and two issuers cannot keep it. `number` is null
 * (unique still holds: many NULLs are allowed), and nothing here invents one.
 *
 * P-149: the deposit terms the order was made under (`deposit_document_percent`,
 * `deposit_documents`, `deposit_forms`) are copies, so a later change of the
 * rule in the settings does not reach an order that exists. NULL = not recorded.
 * `deposit_custom_*` is the individual deposit a person typed.
 *
 * P-83: `status` is set when an order is created (ETL, fixtures) and changed
 * only by {@see TransitionOrder}, which writes the event in the same
 * transaction. Saving an existing order with a dirty `status` from anywhere
 * else throws. This covers the model (`update`, `save`, `forceFill`); a raw
 * query-builder `update` never reaches model events and is not covered.
 */
#[Fillable([
    'site', 'customer_id', 'placed_by_account_id', 'status', 'channel', 'locale', 'pickup_location_id', 'return_location_id',
    'currency', 'total_amount', 'discount_amount', 'discount_reason', 'shipping_amount',
    'delivery_method', 'delivery_city', 'delivery_city_ref', 'delivery_branch_name', 'delivery_branch_ref', 'delivery_branch_address', 'delivery_address',
    'comment', 'legacy_id', 'number',
    'deposit_document_percent', 'deposit_documents', 'deposit_forms', 'deposit_custom_amount', 'deposit_custom_note',
])]
class Order extends Model
{
    protected static function booted(): void
    {
        static::updating(function (Order $order): void {
            if ($order->isDirty('status') && ! TransitionOrder::isOpenFor($order)) {
                throw new LogicException('Order status changes only through '.TransitionOrder::class.' (P-83).');
            }
        });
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
            'deposit_document_percent' => 'integer',
            'deposit_documents' => 'array',
            'deposit_forms' => 'array',
            'deposit_custom_amount' => 'decimal:2',
        ];
    }

    /** P-382: the recorded state of telling about this order; none for an order from before P-376. */
    public function notices(): HasMany
    {
        return $this->hasMany(OrderNotice::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** P-168: what the client left for this order, one row per thing left (ADR 0015). */
    public function deposits(): HasMany
    {
        return $this->hasMany(Deposit::class);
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
