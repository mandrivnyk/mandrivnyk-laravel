<?php

namespace App\Modules\Suppliers\Sync;

use App\Modules\Suppliers\Enums\StockSyncRunMode;
use App\Modules\Suppliers\Enums\StockSyncRunStatus;
use Illuminate\Support\Facades\DB;

/**
 * P-527: THE place that names what a price-list application owns in the catalogue, and the only one the
 * reconciliation with the legacy asks. Before it the stock had its own code in the reconciliation and the price
 * had none; the next column would have been a third exception.
 *
 * ```
 * column of catalogue_product_variants   where the application's word is kept in stock_sync_items
 * stock                                  catalogue_product_variant_id / stock_to
 * price                                  catalogue_product_variant_id / price_to
 *                                        used_variant_id              / used_price_to   (the used twin's PRICE)
 * ```
 *
 * A column with two sources is still ONE column: the used twin is a variant, and its «price» is the same column.
 * To own one more column, add a line to {@see self::COLUMNS}; the reconciliation needs no change.
 *
 * The boundary of the rule (the card's own): a variant is excused for a column ONLY when a FINISHED application
 * (`mode=import`, `status=done`) left a trace row whose value really changed (`<to> IS NOT NULL`), AND the variant
 * still HOLDS the number that run set. One that holds another number (the legacy import put its own back, a person
 * changed it) is compared like any other. A variant with no trace is never excused - the exception is not a way
 * to make a mismatch go away.
 */
class SyncOwnedColumns
{
    /** @var array<string, list<array{variant: string, to: string}>> */
    public const COLUMNS = [
        'stock' => [['variant' => 'catalogue_product_variant_id', 'to' => 'stock_to']],
        'price' => [
            ['variant' => 'catalogue_product_variant_id', 'to' => 'price_to'],
            ['variant' => 'used_variant_id', 'to' => 'used_price_to'],
        ],
    ];

    /**
     * The LAST word of the applications about each variant, per column.
     *
     * @return array<string, array<int, array{to: string, run_id: int, at: string, used: bool}>> column => variant id => word
     */
    public static function lastWords(): array
    {
        $select = ['i.id', 'r.id as run_id', 'r.finished_at'];
        foreach (self::COLUMNS as $sources) {
            foreach ($sources as $source) {
                $select[] = 'i.'.$source['variant'].' as '.$source['variant'];
                $select[] = 'i.'.$source['to'].' as '.$source['to'];
            }
        }
        $select = array_values(array_unique($select));

        $rows = DB::table('stock_sync_items as i')
            ->join('stock_sync_runs as r', 'r.id', '=', 'i.stock_sync_run_id')
            ->where('r.mode', StockSyncRunMode::Import->value)
            ->where('r.status', StockSyncRunStatus::Done->value)
            ->orderBy('i.id')
            ->get($select);

        $last = array_fill_keys(array_keys(self::COLUMNS), []);
        foreach ($rows as $row) {
            foreach (self::COLUMNS as $column => $sources) {
                foreach ($sources as $source) {
                    $variantId = $row->{$source['variant']};
                    $to = $row->{$source['to']};
                    if ($variantId === null || $to === null) {
                        continue;
                    }
                    $last[$column][(int) $variantId] = [
                        'to' => (string) $to,
                        'run_id' => (int) $row->run_id,
                        'at' => (string) $row->finished_at,
                        'used' => $source['to'] !== 'price_to' && $column === 'price',
                    ];
                }
            }
        }

        return $last;
    }

    /**
     * What the reconciliation leaves out: per column, the legacy ids of the variants that still HOLD the word.
     *
     * @return array<string, array<int, array{run_id: int, at: string, used: bool}>> column => legacy id => the run
     */
    public static function held(): array
    {
        $held = array_fill_keys(array_keys(self::COLUMNS), []);
        foreach (self::lastWords() as $column => $words) {
            if ($words === []) {
                continue;
            }
            $now = DB::table('catalogue_product_variants')
                ->whereIn('id', array_keys($words))->whereNotNull('legacy_id')
                ->get(['id', 'legacy_id', $column]);
            foreach ($now as $variant) {
                $word = $words[(int) $variant->id];
                if (self::same($column, $variant->{$column}, $word['to'])) {
                    $held[$column][(int) $variant->legacy_id] = ['run_id' => $word['run_id'], 'at' => $word['at'], 'used' => $word['used']];
                }
            }
        }

        return $held;
    }

    /**
     * The rows of `catalogue_variant_supplier_stocks` (P-526) that an application wrote and which still hold what
     * it wrote. The trace has no «supplier_to», so the row is read through what the trace does keep: the item that
     * changed the total (`stock_to IS NOT NULL`) of the profile whose code is the supplier's, and the file's number
     * (`quantity`) it carried - the number the row was set to. A row that holds another number is no longer the
     * application's work. (Known blind spot: an application that moved ONLY the row and left the total as it was
     * leaves no item; such a row is compared like any other.)
     *
     * @return array<int, array{variant_id: int, supplier_id: int, run_id: int, at: string}>
     */
    public static function heldSupplierRows(): array
    {
        $rows = DB::table('stock_sync_items as i')
            ->join('stock_sync_runs as r', 'r.id', '=', 'i.stock_sync_run_id')
            ->join('stock_sync_suppliers as p', 'p.id', '=', 'i.stock_sync_supplier_id')
            ->join('suppliers as s', 's.code', '=', 'p.code')
            ->join('catalogue_variant_supplier_stocks as vs', function ($join): void {
                $join->on('vs.catalogue_product_variant_id', '=', 'i.catalogue_product_variant_id')->on('vs.supplier_id', '=', 's.id');
            })
            ->where('r.mode', StockSyncRunMode::Import->value)
            ->where('r.status', StockSyncRunStatus::Done->value)
            ->whereNotNull('i.stock_to')
            ->orderBy('i.id')
            ->get(['i.catalogue_product_variant_id as variant_id', 's.id as supplier_id', 'i.quantity as word', 'vs.quantity as held', 'r.id as run_id', 'r.finished_at']);

        $last = [];
        foreach ($rows as $row) {
            $last[$row->variant_id.':'.$row->supplier_id] = $row;
        }

        $out = [];
        foreach ($last as $row) {
            if ((int) $row->held === max(0, (int) $row->word)) {
                $out[] = ['variant_id' => (int) $row->variant_id, 'supplier_id' => (int) $row->supplier_id, 'run_id' => (int) $row->run_id, 'at' => (string) $row->finished_at];
            }
        }

        return $out;
    }

    private static function same(string $column, mixed $stored, string $word): bool
    {
        if ($stored === null) {
            return false;
        }

        return $column === 'stock'
            ? (int) $stored === (int) $word
            : bccomp((string) $stored, $word, 4) === 0;
    }
}
