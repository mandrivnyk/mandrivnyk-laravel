<?php

namespace App\Modules\Suppliers\Sync;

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
        $last = [];
        foreach (SyncOwnedColumns::lastWords()['stock'] as $variantId => $word) {
            $last[$variantId] = ['stock_to' => (int) $word['to'], 'run_id' => $word['run_id'], 'at' => $word['at']];
        }

        return $last;
    }
}
