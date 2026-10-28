<?php

namespace App\Modules\Suppliers\Models;

use App\Models\User;
use App\Modules\Suppliers\Enums\StockSyncRunMode;
use App\Modules\Suppliers\Enums\StockSyncRunStatus;
use App\Modules\Suppliers\Enums\StockSyncSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** P-485: one run of the sync, preview or import, with the legacy's own counters (`shop_stocksync_run`). */
#[Fillable([
    'stock_sync_supplier_id', 'mode', 'source_type', 'file_name', 'status',
    'rows_total', 'rows_valid', 'rows_matched', 'rows_unmatched', 'rows_ambiguous',
    'skus_stock', 'skus_price', 'skus_used', 'skus_zeroed',
    'user_id', 'error', 'started_at', 'finished_at',
])]
class StockSyncRun extends Model
{
    protected function casts(): array
    {
        return [
            'mode' => StockSyncRunMode::class,
            'status' => StockSyncRunStatus::class,
            'source_type' => StockSyncSource::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(StockSyncSupplier::class, 'stock_sync_supplier_id');
    }

    /** P-534: who started it; null for a run of the command line or of a person since deleted. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockSyncItem::class, 'stock_sync_run_id');
    }
}
