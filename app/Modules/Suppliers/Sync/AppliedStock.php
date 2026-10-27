<?php

namespace App\Modules\Suppliers\Sync;

use App\Modules\Suppliers\Enums\StockSyncRunMode;
use App\Modules\Suppliers\Enums\StockSyncRunStatus;
use Illuminate\Support\Facades\DB;

/**
 * P-517: which variants a price-list APPLICATION has set the stock of, and by which run. Only an
 * application that finished (`mode=import`, `status=done`) counts: a preview writes rows too, but it never
 * touches the catalogue, and a failed run was rolled back with its rows.
 *
 * It reads the trace the application leaves in `stock_sync_items` (`stock_to IS NOT NULL` = «this run
 * changed it»), so the answer comes from the database and not from whoever launched the run.
 */
class AppliedStock
{
    /**
     * The LAST application's word about each variant.
     *
     * @return array<int, array{stock_to: int, run_id: int, at: string}> variant id => that word
     */
    public static function lastByVariant(): array
    {
        $rows = DB::table('stock_sync_items as i')
            ->join('stock_sync_runs as r', 'r.id', '=', 'i.stock_sync_run_id')
            ->where('r.mode', StockSyncRunMode::Import->value)
            ->where('r.status', StockSyncRunStatus::Done->value)
            ->whereNotNull('i.stock_to')
            ->whereNotNull('i.catalogue_product_variant_id')
            ->orderBy('i.id')
            ->get(['i.catalogue_product_variant_id as variant_id', 'i.stock_to', 'r.id as run_id', 'r.finished_at']);

        $last = [];
        foreach ($rows as $row) {
            $last[(int) $row->variant_id] = [
                'stock_to' => (int) $row->stock_to,
                'run_id' => (int) $row->run_id,
                'at' => (string) $row->finished_at,
            ];
        }

        return $last;
    }
}
