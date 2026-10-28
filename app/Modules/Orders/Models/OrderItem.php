<?php

namespace App\Modules\Orders\Models;

use App\Modules\Orders\Enums\OrderItemKind;
use App\Modules\Orders\Enums\OrderItemVariantRole;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\RentalBooking;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** docs/architecture/order-schema.md, "order_items" (P-50). */
#[Fillable([
    'order_id', 'catalogue_product_id', 'catalogue_product_variant_id', 'variant_role', 'rental_booking_id',
    'kind', 'name_snapshot', 'unit_price', 'quantity', 'total_price', 'legacy_id',
])]
class OrderItem extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'kind' => OrderItemKind::class,
            'variant_role' => OrderItemVariantRole::class,
            'unit_price' => 'decimal:4',
            'quantity' => 'decimal:3',
            'total_price' => 'decimal:4',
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

    public function variant(): BelongsTo
    {
        return $this->belongsTo(CatalogueProductVariant::class, 'catalogue_product_variant_id');
    }

    public function rentalBooking(): BelongsTo
    {
        return $this->belongsTo(RentalBooking::class);
    }
}
