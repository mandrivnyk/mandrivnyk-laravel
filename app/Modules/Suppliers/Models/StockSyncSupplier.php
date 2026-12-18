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
    'sheet_index', 'skip_rows', 'column_map', 'brands', 'variant_rules', 'attribute_map',
    'price_multiplier', 'price_round', 'default_quantity', 'update_price', 'update_stock', 'zero_missing',
    'used_update', 'used_multiplier', 'used_round',
])]
class StockSyncSupplier extends Model
{
    /** The password never leaves the model by accident: not in a dump, not in a log, not in a JSON answer. */
    protected $hidden = ['auth_password'];

    /**
     * The column defaults, repeated here on purpose (P-489): a profile that has not been read back
     * from the database must behave like a stored one. Without this, `new StockSyncSupplier([...])`
     * carried a NULL where the table says `true`, and a preview run silently proposed no change at
     * all - the switches read as off. Measured on P-489's first run: skus_stock 0 where it should
     * have been 1.
     */
    protected $attributes = [
        'name' => '',
        'is_enabled' => true,
        'sort' => 0,
        'source_type' => 'upload',
        'source_path' => '',
        'source_url' => '',
        'media_url' => '',
        'auth_type' => 'none',
        'auth_login' => '',
        'auth_url' => '',
        'sheet_index' => 0,
        'skip_rows' => 0,
        'price_multiplier' => 1,
        'price_round' => 0,
        'default_quantity' => 0,
        'update_price' => true,
        'update_stock' => true,
        'zero_missing' => true,
        'used_update' => true,
        'used_multiplier' => 0.7,
        'used_round' => 100,
    ];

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
            'attribute_map' => 'array',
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
