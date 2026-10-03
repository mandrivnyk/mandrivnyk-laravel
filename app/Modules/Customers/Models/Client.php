<?php

namespace App\Modules\Customers\Models;

use App\Modules\Customers\Enums\ClientSource;
use App\Modules\Orders\Models\Order;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * docs/architecture/clients-schema.md, "clients" (P-54).
 *
 * `orders.customer_id` has no foreign key yet, but the relation reads fine without one (P-61).
 */
#[Fillable([
    'name', 'phone', 'phone_key', 'email', 'city', 'street', 'region', 'zip', 'country',
    'np_branch', 'source_site', 'comment',
])]
class Client extends Model
{
    protected function casts(): array
    {
        return [
            'source_site' => ClientSource::class,
        ];
    }

    public function legacyLinks(): HasMany
    {
        return $this->hasMany(ClientLegacyLink::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'customer_id');
    }

    /** Bookings reach a client only through the order (rental_bookings has no client column). */
    public function rentalBookings(): HasManyThrough
    {
        return $this->hasManyThrough(RentalBooking::class, Order::class, 'customer_id', 'order_id');
    }
}
