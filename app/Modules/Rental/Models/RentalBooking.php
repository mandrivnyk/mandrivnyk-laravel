<?php

namespace App\Modules\Rental\Models;

use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Enums\BookingStatus;
use App\Modules\Rental\Enums\CancellationKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/architecture/rental-schema.md, "Бронювання" (ADR 0010).
 *
 * `order_id` has no FK constraint: the Orders module's table does not
 * exist yet in this codebase.
 */
#[Fillable([
    'order_id', 'catalogue_product_id', 'quantity', 'date_from', 'date_to',
    'billed_days', 'is_weekend', 'unit_price', 'total_price', 'deposit_amount',
    'status', 'cancellation_kind', 'channel', 'pickup_location_id', 'return_location_id', 'legacy_id',
])]
class RentalBooking extends Model
{
    protected function casts(): array
    {
        return [
            'date_from' => 'date',
            'date_to' => 'date',
            'is_weekend' => 'boolean',
            'unit_price' => 'decimal:4',
            'total_price' => 'decimal:4',
            'deposit_amount' => 'decimal:2',
            'status' => BookingStatus::class,
            'cancellation_kind' => CancellationKind::class,
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }

    public function pickupLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'pickup_location_id');
    }

    public function returnLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'return_location_id');
    }

    /**
     * P-239: the one place that says what "the booking is in the fleet" means: an issue or receipt event,
     * or a unit's occupancy. The order edit refuses such a booking, and the form warns about it, by this.
     *
     * @param  Builder<RentalBooking>  $query
     */
    public function scopeInFleet(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereHas('events')->orWhereHas('occupancies'));
    }

    public function isInFleet(): bool
    {
        return static::query()->whereKey($this->getKey())->inFleet()->exists();
    }

    public function events(): HasMany
    {
        return $this->hasMany(RentalBookingEvent::class, 'booking_id');
    }

    public function occupancies(): HasMany
    {
        return $this->hasMany(Occupancy::class, 'booking_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(RentalBookingRefund::class, 'booking_id');
    }

    public function priceChanges(): HasMany
    {
        return $this->hasMany(RentalBookingPriceChange::class, 'booking_id');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(RentalBookingOffer::class, 'booking_id');
    }
}
