<?php

namespace App\Modules\Suppliers\Sync;

use App\Modules\Suppliers\Enums\StockSyncRunMode;
use App\Modules\Suppliers\Enums\StockSyncRunStatus;
use App\Modules\Suppliers\Models\StockSyncRun;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\Source\FetchedFile;
use App\Modules\Suppliers\PriceList\Source\PriceListFetcher;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * P-490: the one card that really changes the catalogue. The legacy's applier wrote into
 * `shop_product_skus`; ours writes into variants, so this is the piece that is REWRITTEN for our
 * schema rather than carried over - the card says so itself.
 *
 * What it writes, and nothing else:
 *
 * ```
 * a new variant     the stock (the supplier's confirmation that the thing exists) and the price
 * a used variant    the PRICE ONLY, derived from the new one: x 0.7, up to a multiple of 100
 * gone from the file  with zero_missing, the variants of the supplier's own brands get a zero
 * ```
 *
 * THE USED STOCK IS NEVER TOUCHED. A used thing here is ONE thing and it is physically ours (P-447);
 * the supplier knows nothing about it and may only move its price.
 *
 * THE PLAN IS THE PREVIEW'S. This does not compute its own: it asks {@see PreviewRun} for the report
 * with `save: false` and writes exactly what is in it. That is why «apply did something the preview
 * did not show» cannot happen quietly - and {@see ApplyResult::drift()} measures it anyway.
 *
 * THE RUN'S JOURNAL AND THE TRANSACTION. The card asks for one transaction «with the journal», and
 * the two halves of that pull apart: a row written inside the transaction disappears with it, so an
 * interrupted run would leave NOTHING to look at. So the run row is created BEFORE (status
 * `running`), the catalogue changes are one transaction, and the row is finished after with `done`
 * or `failed` and the error. The catalogue is never half-changed, and the interruption is visible.
 */
class ApplyRun
{
    public static function of(StockSyncSupplier $supplier, ?FetchedFile $file = null, ?int $userId = null): ApplyResult
    {
        $startedAt = now();
        $ours = $file === null;
        $file ??= PriceListFetcher::fetch($supplier);

        try {
            // The plan first, and with no trace of its own: one preview, one apply, one report.
            $plan = PreviewRun::of($supplier, $file, save: false, userId: $userId);

            $run = StockSyncRun::create(array_merge($plan->counters, [
                'stock_sync_supplier_id' => $supplier->id,
                'mode' => StockSyncRunMode::Import,
                'source_type' => $supplier->source_type,
                'file_name' => $file->name,
                'status' => StockSyncRunStatus::Running,
                'user_id' => $userId,
                'started_at' => $startedAt,
            ]));

            try {
                $written = DB::transaction(fn (): array => self::write($plan));
            } catch (Throwable $broken) {
                $run->update([
                    'status' => StockSyncRunStatus::Failed,
                    'error' => mb_substr($broken->getMessage(), 0, 2000),
                    'finished_at' => now(),
                ]);

                return new ApplyResult($plan, ['stock' => 0, 'price' => 0, 'used' => 0, 'zeroed' => 0], (int) $run->id, ok: false, error: $broken->getMessage());
            }

            $run->update(['status' => StockSyncRunStatus::Done, 'finished_at' => now()]);

            return new ApplyResult($plan, $written, (int) $run->id);
        } finally {
            if ($ours) {
                $file->cleanup();
            }
        }
    }

    /**
     * Writes the plan, row by row. Every value comes from the report's `changes` - the same pairs the
     * preview printed - so nothing is recomputed here and nothing can differ.
     *
     * @return array{stock: int, price: int, used: int, zeroed: int}
     */
    private static function write(PreviewReport $plan): array
    {
        $written = ['stock' => 0, 'price' => 0, 'used' => 0, 'zeroed' => 0];

        foreach ($plan->changing() as $row) {
            $fields = [];
            if (isset($row['changes']['stock'])) {
                $fields['stock'] = $row['changes']['stock']['to'];
            }
            if (isset($row['changes']['price'])) {
                $fields['price'] = $row['changes']['price']['to'];
            }
            if ($fields !== []) {
                DB::table('catalogue_product_variants')->where('id', $row['variant_id'])->update($fields);
                $written['stock'] += isset($fields['stock']) ? 1 : 0;
                $written['price'] += isset($fields['price']) ? 1 : 0;
            }
            // The used twin: its PRICE, and never its stock.
            foreach ($row['changes']['used'] ?? [] as $used) {
                DB::table('catalogue_product_variants')->where('id', $used['variant_id'])->update(['price' => $used['to']]);
                $written['used']++;
            }
        }

        foreach ($plan->zeroed as $variant) {
            DB::table('catalogue_product_variants')->where('id', $variant['variant_id'])->update(['stock' => 0]);
            $written['zeroed']++;
        }

        return $written;
    }
}
