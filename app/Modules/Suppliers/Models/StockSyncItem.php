<?php

namespace App\Modules\Suppliers\Models;

use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P-485: one parsed row of a price list - the supplier's own fields, and what we matched them to. From the
 * legacy's `shop_stocksync_item`; `sku_id` is its word for a variant, so here the columns say `variant`.
 *
 * The row has no `timestamps()`: it belongs to its run, which carries the time, and there are as many of
 * these as the price list has lines.
 */
#[Fillable([
    'stock_sync_run_id', 'stock_sync_supplier_id', 'row_number', 'match_key',
    'barcode', 'vendor_code', 'name', 'brand', 'color', 'size', 'price', 'price_opt', 'quantity',
    'catalogue_product_id', 'catalogue_product_variant_id', 'used_variant_id', 'used_price', 'status', 'message',
    'stock_from', 'stock_to', 'price_from', 'price_to', 'used_price_from', 'used_price_to',
])]
class StockSyncItem extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'status' => StockSyncItemStatus::class,
            'price' => 'decimal:4',
            'price_opt' => 'decimal:4',
            'used_price' => 'decimal:4',
            'price_from' => 'decimal:4',
            'price_to' => 'decimal:4',
            'used_price_from' => 'decimal:4',
            'used_price_to' => 'decimal:4',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(StockSyncRun::class, 'stock_sync_run_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(StockSyncSupplier::class, 'stock_sync_supplier_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogueProduct::class, 'catalogue_product_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(CatalogueProductVariant::class, 'catalogue_product_variant_id');
    }

    public function usedVariant(): BelongsTo
    {
        return $this->belongsTo(CatalogueProductVariant::class, 'used_variant_id');
    }
}
