<?php

namespace App\Modules\Suppliers\Models;

use App\Modules\Suppliers\Enums\StockSyncAuth;
use App\Modules\Suppliers\Enums\StockSyncSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * P-485: the supplier profile of the stock sync - how to fetch that supplier's price list, how to read its
 * columns, and what to do with the numbers. Carried over from the legacy plugin's `shop_stocksync_supplier`.
 *
 * This is NOT {@see Supplier}: that one is the catalogue's supplier (six rows, P-14) whose stock a variant
 * carries. Whether the two should ever point at each other is a decision, not a gap, and the legacy keeps
 * them apart as well - so nothing here invents a link.
 *
 * `auth_password` is a live credential of a third party. It is cast `encrypted`, so the column holds
 * ciphertext, and it is never written into a report, a log or a run's `error` (CLAUDE.md: that table in
 * the legacy is exactly where a `SELECT *` once printed two live passwords).
 */
#[Fillable([
    'code', 'name', 'is_enabled', 'sort',
    'source_type', 'source_path', 'source_url', 'media_url',
    'auth_type', 'auth_login', 'auth_password', 'auth_url', 'auth_extra',
    'sheet_index', 'skip_rows', 'column_map', 'brands', 'variant_rules',
    'price_multiplier', 'price_round', 'default_quantity', 'update_price', 'update_stock', 'zero_missing',
    'used_update', 'used_multiplier', 'used_round',
])]
class StockSyncSupplier extends Model
{
    /** The password never leaves the model by accident: not in a dump, not in a log, not in a JSON answer. */
    protected $hidden = ['auth_password'];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'source_type' => StockSyncSource::class,
            'auth_type' => StockSyncAuth::class,
            'auth_password' => 'encrypted',
            'auth_extra' => 'array',
            'column_map' => 'array',
            'brands' => 'array',
            'variant_rules' => 'array',
            'update_price' => 'boolean',
            'update_stock' => 'boolean',
            'zero_missing' => 'boolean',
            'used_update' => 'boolean',
        ];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(StockSyncRun::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockSyncItem::class);
    }
}
