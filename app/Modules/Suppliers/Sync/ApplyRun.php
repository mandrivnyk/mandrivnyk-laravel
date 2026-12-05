<?php

namespace App\Modules\Suppliers\Sync;

use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Enums\StockSyncRunMode;
use App\Modules\Suppliers\Enums\StockSyncRunStatus;
use App\Modules\Suppliers\Models\StockSyncItem;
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
 * a new variant     the supplier's row (P-526: {@see SupplierShare}; the total moves by the difference, the
 *                     shop's own part stays) and the price
 * a used variant    the PRICE ONLY, derived from the new one: x 0.7, up to a multiple of 100
 * gone from the file  with zero_missing, the supplier's OWN part of the variants of its brands goes to zero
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
                $written = DB::transaction(fn (): array => self::write($plan, (int) $run->id, (int) $supplier->id, $supplier));
            } catch (Throwable $broken) {
                $run->update([
                    'status' => StockSyncRunStatus::Failed,
                    'error' => mb_substr($broken->getMessage(), 0, 2000),
                    // Rolled back: nothing landed, and the row must not keep the plan's numbers as if it had.
                    'skus_stock' => 0, 'skus_price' => 0, 'skus_used' => 0, 'skus_zeroed' => 0,
                    'finished_at' => now(),
                ]);

                return new ApplyResult($plan, ['stock' => 0, 'price' => 0, 'used' => 0, 'zeroed' => 0], (int) $run->id, ok: false, error: $broken->getMessage());
            }

            // P-517: the row keeps what the database took, not what the plan intended.
            $run->update([
                'status' => StockSyncRunStatus::Done,
                'finished_at' => now(),
                'skus_stock' => $written['stock'],
                'skus_price' => $written['price'],
                'skus_used' => $written['used'],
                'skus_zeroed' => $written['zeroed'],
            ]);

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
     * P-517: the counters are what the database SAID. `update()` returns the rows it really changed, so
     * a field already holding the value counts zero (the legacy's applier refused to count intent too:
     * «лише те, що РЕАЛЬНО збереглось - інакше звіт бреше "змінено", хоча ні»). Each field is its own
     * `update`, because one combined statement could not say which of the two had landed. A row that
     * touched something leaves its «було -> стало» in `stock_sync_items`; the file's unmatched rows leave
     * no row at all (the run carries their number).
     *
     * @return array{stock: int, price: int, used: int, zeroed: int}
     */
    public static function write(PreviewReport $plan, int $runId, int $supplierId, ?StockSyncSupplier $profile = null): array
    {
        // P-526: the catalogue's supplier whose ROW takes the file's number; made on the first write that needs it.
        $shareId = null;
        $writeRow = function (int $variantId, int $quantity) use (&$shareId, $profile): void {
            if ($profile === null) {
                return;
            }
            $shareId ??= SupplierShare::ensureSupplier($profile);
            SupplierShare::write($variantId, $shareId, $quantity);
        };
        $written = ['stock' => 0, 'price' => 0, 'used' => 0, 'zeroed' => 0];
        $items = [];

        foreach ($plan->changing() as $row) {
            $item = PreviewRun::itemRow($row, $runId, $supplierId);
            $touched = false;

            if (isset($row['changes']['supplier'])) {
                $writeRow((int) $row['variant_id'], (int) $row['changes']['supplier']['to']);
            }
            if (isset($row['changes']['stock'])) {
                $landed = DB::table('catalogue_product_variants')->where('id', $row['variant_id'])->update(['stock' => $row['changes']['stock']['to']]);
                $written['stock'] += $landed > 0 ? 1 : 0;
                if ($landed > 0) {
                    $item['stock_from'] = $row['changes']['stock']['from'];
                    $item['stock_to'] = $row['changes']['stock']['to'];
                    $touched = true;
                }
            }
            if (isset($row['changes']['price'])) {
                $landed = DB::table('catalogue_product_variants')->where('id', $row['variant_id'])->update(['price' => $row['changes']['price']['to']]);
                $written['price'] += $landed > 0 ? 1 : 0;
                if ($landed > 0) {
                    $item['price_from'] = $row['changes']['price']['from'];
                    $item['price_to'] = $row['changes']['price']['to'];
                    $touched = true;
                }
            }

            // The used twins: their PRICE, and never their stock. The row carries the first twin (as in the
            // preview); another twin is a row of its own, so every touched variant has exactly one pair.
            $twinRows = [];
            foreach ($row['changes']['used'] ?? [] as $used) {
                $landed = DB::table('catalogue_product_variants')->where('id', $used['variant_id'])->update(['price' => $used['to']]);
                if ($landed === 0) {
                    continue;
                }
                $written['used']++;
                $twinRows[] = ['id' => (int) $used['variant_id'], 'from' => $used['from'], 'to' => $used['to']];
            }
            $first = $twinRows[0] ?? null;
            if ($first !== null && $first['id'] === ($row['used'][0] ?? null)) {
                $item['used_price_from'] = $first['from'];
                $item['used_price_to'] = $first['to'];
                $touched = true;
                array_shift($twinRows);
            }
            if ($touched) {
                $item['message'] = 'Застосовано';
                $items[] = $item;
            }
            foreach ($twinRows as $twin) {
                $items[] = array_merge($item, [
                    'used_variant_id' => $twin['id'],
                    'stock_from' => null, 'stock_to' => null, 'price_from' => null, 'price_to' => null,
                    'used_price_from' => $twin['from'], 'used_price_to' => $twin['to'],
                    'message' => 'Застосовано: ціна вживаного',
                ]);
            }
        }

        // P-525: a shared key's variants, after the matched ones as in the legacy. One row of the trace per
        // variant that really changed; the position of the file is the same for all of them.
        foreach ($plan->sharedTargets() as $target) {
            if ($target['changes'] === []) {
                continue;
            }
            $item = PreviewRun::sharedItemRow($target['row'], $target, $runId, $supplierId);
            $touched = false;
            if (isset($target['changes']['supplier'])) {
                $writeRow((int) $target['variant_id'], (int) $target['changes']['supplier']['to']);
            }
            foreach (['stock' => 'stock', 'price' => 'price'] as $field => $column) {
                if (! isset($target['changes'][$field])) {
                    continue;
                }
                $landed = DB::table('catalogue_product_variants')->where('id', $target['variant_id'])->update([$column => $target['changes'][$field]['to']]);
                if ($landed === 0) {
                    continue;
                }
                $written[$field]++;
                $item[$field.'_from'] = $target['changes'][$field]['from'];
                $item[$field.'_to'] = $target['changes'][$field]['to'];
                $touched = true;
            }
            if ($touched) {
                $item['message'] = 'Застосовано: спільний ключ';
                $items[] = $item;
            }
        }

        foreach ($plan->zeroed as $variant) {
            // P-526: the supplier's row goes to zero and the total by the same amount; the shop's part stays.
            if ($variant['supplier_changes']) {
                $writeRow((int) $variant['variant_id'], 0);
            }
            $landed = DB::table('catalogue_product_variants')->where('id', $variant['variant_id'])->update(['stock' => $variant['stock_to']]);
            if ($landed === 0) {
                continue;
            }
            $written['zeroed']++;
            $items[] = [
                'stock_sync_run_id' => $runId,
                'stock_sync_supplier_id' => $supplierId,
                'row_number' => 0,
                'match_key' => '',
                // P-658: the article of OUR variant and the name of its product - the row has no line in the
                // file to take them from, and without them the screen said «обнулено» about «—».
                'barcode' => '', 'vendor_code' => $variant['vendor_code'], 'name' => $variant['name'],
                'brand' => '', 'color' => '', 'size' => '',
                'price' => 0, 'price_opt' => 0, 'quantity' => 0,
                'catalogue_product_id' => $variant['product_id'],
                'catalogue_product_variant_id' => $variant['variant_id'],
                'used_variant_id' => null,
                'used_price' => 0,
                'status' => StockSyncItemStatus::Zeroed->value,
                'message' => 'Немає у прайсі — обнулено',
                'stock_from' => $variant['stock_from'], 'stock_to' => $variant['stock_to'],
                'price_from' => null, 'price_to' => null, 'used_price_from' => null, 'used_price_to' => null,
            ];
        }

        foreach (array_chunk($items, 500) as $chunk) {
            StockSyncItem::insert($chunk);
        }

        return $written;
    }
}
