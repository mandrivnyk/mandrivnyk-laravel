<?php

namespace App\Modules\Suppliers\Sync;

use App\Modules\Suppliers\Enums\StockSyncItemStatus;
use App\Modules\Suppliers\Enums\StockSyncRunMode;
use App\Modules\Suppliers\Enums\StockSyncRunStatus;
use App\Modules\Suppliers\Matching\PriceListMatcher;
use App\Modules\Suppliers\Matching\UsedPrice;
use App\Modules\Suppliers\Matching\VariantIndex;
use App\Modules\Suppliers\Models\StockSyncItem;
use App\Modules\Suppliers\Models\StockSyncRun;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\PriceList\PriceProfile;
use App\Modules\Suppliers\PriceList\PriceRows;
use App\Modules\Suppliers\PriceList\SheetReader;
use App\Modules\Suppliers\PriceList\Source\FetchedFile;
use App\Modules\Suppliers\PriceList\Source\PriceListFetcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P-489: the dry run - the one thing that can be shown to the owner BEFORE the catalogue changes, and
 * the only way to measure the real matching percentage on a real price list while risking nothing. The
 * legacy's runner has exactly two public doors, `preview()` and `apply()`; this is the first.
 *
 * IT WRITES NO ROW OF THE CATALOGUE. Not an `update`, not a «safe» one. What it may write is the run
 * and its rows - the tables P-485 made for exactly that - and even those only when asked: `save:
 * false` leaves no trace at all, which is what a look at the development catalogue needs.
 *
 * Every number in the report is a difference: what the variant holds now and what the file would make
 * of it. The three the profile allows are separate switches (`update_stock`, `update_price`,
 * `used_update`), and a switch that is off produces no difference at all - not a difference nobody
 * applies.
 */
class PreviewRun
{
    public static function of(StockSyncSupplier $supplier, ?FetchedFile $file = null, bool $save = true, ?int $userId = null): PreviewReport
    {
        $startedAt = now();
        $ours = $file === null;
        $file ??= PriceListFetcher::fetch($supplier);

        try {
            $profile = PriceProfile::of($supplier);
            $sheet = SheetReader::open($file->path);
            $sheetRows = $sheet->readSheet($profile->sheetIndex);
            $items = PriceRows::aggregate(PriceRows::of($sheetRows, $profile));

            $index = new VariantIndex($profile->columns->matchTarget);
            $rows = PriceListMatcher::of(array_values($items), $index);
            $rows = self::withChanges($rows, $supplier, $index);

            $supplied = array_values(array_filter(array_map(fn (array $row): ?int => $row['variant_id'], $rows)));
            $zeroed = SupplierScope::absentToZero($supplier, $index, $supplied);

            $counters = self::counters($sheetRows, $rows, $zeroed);
            $runId = $save ? self::persist($supplier, $file, $counters, $rows, $startedAt, $userId) : null;

            return new PreviewReport($supplier->code, $file->name, $counters, $rows, $zeroed, $runId);
        } finally {
            if ($ours) {
                $file->cleanup();
            }
        }
    }

    /**
     * What each matched row WOULD change, as a pair of «from» and «to». A row that would change
     * nothing keeps an empty `changes` - that is how «443 rows, 28 matched, 6 of them actually
     * different» can be said at all.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function withChanges(array $rows, StockSyncSupplier $supplier, VariantIndex $index): array
    {
        $variantIds = array_values(array_filter(array_map(fn (array $row): ?int => $row['variant_id'], $rows)));
        $sharedIds = array_merge(...array_map(fn (array $row): array => array_column($row['candidate_variants'] ?? [], 'id'), $rows));
        $variantIds = array_merge($variantIds, $sharedIds);
        $usedIds = array_merge(...array_map(fn (array $row): array => $row['used'], $rows));
        $current = DB::table('catalogue_product_variants')
            ->whereIn('id', array_merge($variantIds, $usedIds) ?: [0])
            ->get(['id', 'stock', 'price'])
            ->keyBy('id');

        // P-525: the keys the file itself leaves ambiguous, and the variants already claimed by one of them.
        $ambiguousKeys = [];
        foreach ($rows as $row) {
            if ($row['status'] === StockSyncItemStatus::Ambiguous->value) {
                $ambiguousKeys[$row['match_key']] = true;
            }
        }
        $claimed = [];
        // P-526: what the suppliers' rows already say about every variant the file can reach.
        $held = SupplierShare::rows(array_merge($variantIds, $usedIds), SupplierShare::supplierId($supplier));

        foreach ($rows as $number => $row) {
            $rows[$number]['changes'] = [];
            $rows[$number]['used_price'] = null;
            $rows[$number]['shared'] = [];
            if ($row['status'] === StockSyncItemStatus::Ambiguous->value) {
                $rows[$number]['shared'] = self::sharedChanges($row, $supplier, $index, $current, $ambiguousKeys, $claimed, $held);

                continue;
            }
            if ($row['status'] !== StockSyncItemStatus::Matched->value || ! isset($current[$row['variant_id']])) {
                continue;
            }
            $variant = $current[$row['variant_id']];
            $changes = [];

            if ($supplier->update_stock) {
                // P-526: the supplier's number goes to ITS row; the total moves by the difference.
                $changes += SupplierShare::change($variant->stock === null ? null : (int) $variant->stock, $held[$variant->id] ?? [], (int) $row['quantity']);
            }
            if ($supplier->update_price && $row['price'] > 0) {
                $from = $variant->price === null ? null : round((float) $variant->price, 2);
                $to = round($row['price'], 2);
                if ($from !== $to) {
                    $changes['price'] = ['from' => $from, 'to' => $to];
                }
            }
            if ($supplier->used_update && $row['price'] > 0) {
                $usedPrice = UsedPrice::ofSupplier($row['price'], $supplier);
                $rows[$number]['used_price'] = $usedPrice;
                foreach ($row['used'] as $usedId) {
                    $from = isset($current[$usedId]) && $current[$usedId]->price !== null ? round((float) $current[$usedId]->price, 2) : null;
                    if ($from !== round($usedPrice, 2)) {
                        $changes['used'][] = ['variant_id' => $usedId, 'from' => $from, 'to' => round($usedPrice, 2)];
                    }
                }
            }

            $rows[$number]['changes'] = $changes;
        }

        return $rows;
    }

    /**
     * P-525: a key that SEVERAL new variants carry is not «unknown whom to update» - the supplier described
     * all of them with one line (different colours or sizes under one article), so the legacy's
     * `sharedIdentifierPlanRows` gives EVERY one of them the line's stock and price. The matcher still
     * picks nobody (it is right about that); this is the step after it.
     *
     * The legacy's two details are kept: a variant takes the FIRST of its own keys that is ambiguous in the
     * file (so it is planned once even when two ambiguous rows reach it), and the profile's switches decide
     * as everywhere else. The used twins are not in the index at all, so they stay aside.
     *
     * @param  array<string, mixed>  $row
     * @param  Collection<int, object>  $current
     * @param  array<string, true>  $ambiguousKeys
     * @param  array<int, true>  $claimed
     * @param  array<int, array{sum: int, own: ?int}>  $held
     * @return list<array{variant_id: int, product_id: int, changes: array<string, array{from: mixed, to: mixed}>}>
     */
    private static function sharedChanges(array $row, StockSyncSupplier $supplier, VariantIndex $index, $current, array $ambiguousKeys, array &$claimed, array $held): array
    {
        $out = [];
        foreach ($row['candidate_variants'] as $candidate) {
            $id = (int) $candidate['id'];
            $first = null;
            foreach ($index->keysOf($id) as $key) {
                if (isset($ambiguousKeys[$key])) {
                    $first = $key;
                    break;
                }
            }
            if ($first !== $row['match_key'] || isset($claimed[$id]) || ! isset($current[$id])) {
                continue;
            }
            $claimed[$id] = true;
            $variant = $current[$id];
            $changes = [];
            if ($supplier->update_stock) {
                // P-526: the supplier's number goes to ITS row; the total moves by the difference.
                $changes += SupplierShare::change($variant->stock === null ? null : (int) $variant->stock, $held[$variant->id] ?? [], (int) $row['quantity']);
            }
            if ($supplier->update_price && $row['price'] > 0) {
                $from = $variant->price === null ? null : round((float) $variant->price, 2);
                $to = round($row['price'], 2);
                if ($from !== $to) {
                    $changes['price'] = ['from' => $from, 'to' => $to];
                }
            }
            $out[] = ['variant_id' => $id, 'product_id' => (int) $candidate['product_id'], 'changes' => $changes];
        }

        return $out;
    }

    /**
     * @param  array<int, array<int, string>>  $sheetRows
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $zeroed
     * @return array{rows_total: int, rows_valid: int, rows_matched: int, rows_unmatched: int, rows_ambiguous: int, skus_stock: int, skus_price: int, skus_used: int, skus_zeroed: int}
     */
    private static function counters(array $sheetRows, array $rows, array $zeroed): array
    {
        $withStatus = fn (StockSyncItemStatus $status): int => count(array_filter($rows, fn (array $row): bool => $row['status'] === $status->value));
        // P-525: a shared key's variants are counted by variant, like the used twins - one line, several SKUs.
        $withChange = fn (string $kind): int => count(array_filter($rows, fn (array $row): bool => isset($row['changes'][$kind])))
            + array_sum(array_map(fn (array $row): int => count(array_filter($row['shared'] ?? [], fn (array $target): bool => isset($target['changes'][$kind]))), $rows));

        return [
            'rows_total' => count($sheetRows),
            'rows_valid' => count($rows),
            'rows_matched' => $withStatus(StockSyncItemStatus::Matched),
            'rows_unmatched' => $withStatus(StockSyncItemStatus::Unmatched),
            'rows_ambiguous' => $withStatus(StockSyncItemStatus::Ambiguous),
            'skus_stock' => $withChange('stock'),
            'skus_price' => $withChange('price'),
            // One row may carry several used twins, so these are counted as variants, not as rows.
            'skus_used' => array_sum(array_map(fn (array $row): int => count($row['changes']['used'] ?? []), $rows)),
            'skus_zeroed' => count($zeroed),
        ];
    }

    /**
     * The run and its rows are kept, so the report reads a second time without downloading the price
     * list again - the card asks for exactly that, and it is the run tables, never the catalogue.
     *
     * @param  array<string, int>  $counters
     * @param  list<array<string, mixed>>  $rows
     */
    private static function persist(StockSyncSupplier $supplier, FetchedFile $file, array $counters, array $rows, \DateTimeInterface $startedAt, ?int $userId): int
    {
        $run = StockSyncRun::create(array_merge($counters, [
            'stock_sync_supplier_id' => $supplier->id,
            'mode' => StockSyncRunMode::Preview,
            'source_type' => $supplier->source_type,
            'file_name' => $file->name,
            'status' => StockSyncRunStatus::Done,
            'user_id' => $userId,
            'started_at' => $startedAt,
            'finished_at' => now(),
        ]));

        // P-525: a shared key is ONE position of the file and SEVERAL variants, and `stock_sync_items` has one
        // variant column - so the position leaves a row per variant it reaches, the same rows the
        // application leaves.
        $items = [];
        foreach ($rows as $row) {
            if ($row['status'] === StockSyncItemStatus::Ambiguous->value && ($row['shared'] ?? []) !== []) {
                foreach ($row['shared'] as $target) {
                    $items[] = self::sharedItemRow($row, $target, (int) $run->id, (int) $supplier->id);
                }

                continue;
            }
            $items[] = self::itemRow($row, (int) $run->id, (int) $supplier->id);
        }
        foreach (array_chunk($items, 500) as $chunk) {
            StockSyncItem::insert($chunk);
        }

        return (int) $run->id;
    }

    /**
     * One row of the file as `stock_sync_items` keeps it. The application (P-517) writes its touched rows
     * through the same mapping, so a row reads the same whichever of the two left it.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function itemRow(array $row, int $runId, int $supplierId): array
    {
        return [
            'stock_sync_run_id' => $runId,
            'stock_sync_supplier_id' => $supplierId,
            'row_number' => $row['row_number'],
            'match_key' => mb_substr($row['match_key'], 0, 64),
            'barcode' => mb_substr((string) ($row['barcode'] ?? ''), 0, 64),
            'vendor_code' => mb_substr((string) ($row['vendor_code'] ?? ''), 0, 64),
            'name' => mb_substr($row['name'], 0, 255),
            'brand' => mb_substr((string) ($row['brand'] ?? ''), 0, 100),
            'color' => mb_substr((string) ($row['color'] ?? ''), 0, 100),
            'size' => mb_substr((string) ($row['size'] ?? ''), 0, 50),
            'price' => $row['price'],
            'price_opt' => $row['price_opt'] ?? 0,
            'quantity' => $row['quantity'],
            'catalogue_product_id' => $row['product_id'],
            'catalogue_product_variant_id' => $row['variant_id'],
            'used_variant_id' => $row['used'][0] ?? null,
            'used_price' => $row['used_price'] ?? 0,
            'status' => $row['status'],
            'message' => mb_substr(self::message($row), 0, 255),
            'stock_from' => null,
            'stock_to' => null,
            'price_from' => null,
            'price_to' => null,
            'used_price_from' => null,
            'used_price_to' => null,
        ];
    }

    /**
     * P-525: the row of ONE variant a shared key reaches. The application fills the «було -> стало»
     * pairs of the same row; the preview leaves them empty, as it does for every row.
     *
     * @param  array<string, mixed>  $row
     * @param  array{variant_id: int, product_id: int, changes: array<string, mixed>}  $target
     * @return array<string, mixed>
     */
    public static function sharedItemRow(array $row, array $target, int $runId, int $supplierId): array
    {
        return array_merge(self::itemRow($row, $runId, $supplierId), [
            'catalogue_product_id' => $target['product_id'],
            'catalogue_product_variant_id' => $target['variant_id'],
            'used_variant_id' => null,
            'used_price' => 0,
            'message' => mb_substr(self::message($row).(array_diff(array_keys($target['changes']), ['supplier']) === [] ? ': змінювати нічого' : ': '.implode(', ', array_map(fn (string $field): string => $field === 'stock' ? 'залишок' : 'ціна', array_values(array_diff(array_keys($target['changes']), ['supplier']))))), 0, 255),
        ]);
    }

    /** @param  array<string, mixed>  $row */
    private static function message(array $row): string
    {
        return match ($row['status']) {
            StockSyncItemStatus::Ambiguous->value => 'Спільний ключ у '.$row['candidates'].' нових варіантах — оновляться всі',
            StockSyncItemStatus::Unmatched->value => 'Немає в каталозі',
            default => array_diff(array_keys($row['changes']), ['supplier']) === [] ? 'Збіглося, змінювати нічого' : 'Збіглося: '.implode(', ', array_diff(array_keys($row['changes']), ['supplier'])),
        };
    }
}
