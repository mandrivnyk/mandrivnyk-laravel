<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Legacy\Etl\VanishedFromSource;
use App\Modules\Suppliers\Sync\SyncOwnedColumns;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `rental:catalogue:variants:verify` — docs/tasks/E-06-product-variants-etl.md,
 * "Готово, коли". Every expectation is rebuilt from the legacy database by
 * the card's own rules, never trusted from what the importer wrote —
 * same discipline as `CatalogueReconciler`.
 *
 * Deliberately does **not** reconcile `catalogue_variant_stocks` (row count,
 * `quantity` sum, per-location breakdown). E-06
 * (docs/tasks/E-06-product-variants-etl.md, "Постачальники й запас") found
 * that the legacy rows once proposed as "our" stock are supplier
 * placeholders, not real stock-keeping — 24 warehouse rows of exactly 100,
 * plus a 10000 and a 976 in the shop — and the owner decided against
 * carrying them over: the importer stopped writing `catalogue_variant_stocks`,
 * and the 35 legacy rows (with the `storage` location they implied) were
 * deleted. P-29 (docs/tasks/P-29-variant-stock-reconciliation.md) found this
 * reconciler still asserting against those deleted rows months later, red
 * for data we deliberately never carry over. `checkStocks()` now only
 * reports `catalogue_variant_stocks`'s row count as *information* — no
 * legacy expectation to compare against, same pattern as
 * `CatalogueReconciler::reportUnowned()` — so a future non-zero count stays
 * visible instead of silent. Supplier availability
 * (`catalogue_variant_supplier_stocks`) is unaffected and still fully
 * reconciled. Do not reintroduce an own-stock check here without a new ADR
 * overturning E-06's decision — that is what this docblock exists to stop.
 */
class VariantReconciler
{
    public function __construct(private readonly LegacyVariantSource $legacy) {}

    public function run(): ReconciliationReport
    {
        $report = new ReconciliationReport;

        $suppliers = $this->legacy->suppliers();
        $variants = $this->legacy->variants();
        $ukNames = $this->legacy->variantUkNames();
        $warehouseStockRows = $this->legacy->warehouseStockRows();
        $supplierBySku = $this->legacy->warehouseSupplierBySku();

        $this->checkSuppliers($report, $suppliers);
        $this->checkVariants($report, $variants, $ukNames);
        $this->checkStocks($report, $warehouseStockRows, $supplierBySku, $variants, $suppliers);

        return $report;
    }

    private function checkSuppliers(ReconciliationReport $report, Collection $suppliers): void
    {
        $report->info('-- Постачальники --');
        $report->check('suppliers (COUNT)', $suppliers->count(), DB::table('suppliers')->whereNotNull('legacy_id')->count());

        $codes = [];
        $names = [];
        foreach ($suppliers as $row) {
            $codes[(int) $row->id] = $row->code;
            $names[(int) $row->id] = $row->name;
        }

        $supplierRow = fn (int $legacyId) => DB::table('suppliers')->where('legacy_id', $legacyId);
        $this->checkText($report, 'suppliers.code', $codes, $supplierRow, 'code', DB::table('suppliers'));
        $this->checkText($report, 'suppliers.name', $names, $supplierRow, 'name', DB::table('suppliers'));

        $expectedActive = $suppliers->filter(fn ($row) => (bool) $row->enabled)->count();
        $report->check('suppliers активних', $expectedActive, DB::table('suppliers')->where('is_active', true)->count());
    }

    /**
     * @param  array<int, string>  $ukNames
     */
    private function checkVariants(ReconciliationReport $report, Collection $variants, array $ukNames): void
    {
        $report->info('-- Варіанти --');
        // P-527: ONE question for every column a price-list application owns (SyncOwnedColumns names them).
        $held = SyncOwnedColumns::held();
        $skipped = $held['stock'];
        $skippedPrice = $held['price'];
        // P-64: every count and sum below is taken over the rows this ETL
        // owns (`legacy_id IS NOT NULL`), never over the whole table — a
        // variant a person made by hand (and its names) is not a discrepancy
        // and must not turn a check red. Same stance as
        // `CatalogueReconciler::reportUnowned()`: those rows are named by
        // number, not compared. Before P-64 the last line here asserted
        // "variants without legacy_id: 0"; with a form that creates them, that
        // assertion would have gone red on the first hand-made one.
        $owned = fn () => DB::table('catalogue_product_variants')->whereNotNull('legacy_id');
        $ownedTranslations = fn () => DB::table('catalogue_variant_translations as t')
            ->join('catalogue_product_variants as ov', 'ov.id', '=', 't.catalogue_product_variant_id')
            ->whereNotNull('ov.legacy_id');

        $report->check('catalogue_product_variants (COUNT)', $variants->count(), $owned()->count());

        // P-331: the COUNT above says the numbers differ; this says which rows and why. Both stay.
        $vanished = VanishedFromSource::ids($owned()->pluck('legacy_id'), $variants->pluck('id'));
        $report->check('варіантів, яких уже немає в легасі (мають лишатися 0)', 0, count($vanished));
        if ($vanished !== []) {
            $report->info('  '.VanishedFromSource::line('варіанти без SKU в легасі, shop_product_skus.id', $vanished));
        }

        $expectedUsed = 0;
        $priceSum = '0';
        $priceFilled = 0;
        $articleFilled = 0;
        $barcodeFilled = 0;
        $availableCount = 0;
        $ruNames = [];
        $articles = [];
        $barcodes = [];
        $prices = [];
        $conditions = [];
        $availability = [];
        $stocks = [];
        $stockPositive = 0;
        $stockZero = 0;
        $stockNull = 0;
        $expectedUkCount = 0;

        foreach ($variants as $row) {
            $used = LegacyUsedPricePolicy::matchesUsedLabel($row->name, $row->sku);
            if ($used) {
                $expectedUsed++;
            }

            $price = (float) $row->price;
            if (! isset($skippedPrice[(int) $row->id])) {
                $prices[(int) $row->id] = $price > 0 ? $this->money($row->price) : null;
                if ($price > 0) {
                    $priceFilled++;
                    $priceSum = bcadd($priceSum, $this->money($row->price), 2);
                }
            }

            $conditions[(int) $row->id] = $used ? 'used' : 'new';
            $availability[(int) $row->id] = ((bool) $row->available) ? '1' : '0';

            // P-483: the stock, row by row. NULL is a value (a used piece, not counted) and is never read as zero.
            // P-517: a variant whose stock a price-list application set is not compared with the legacy,
            // and the three counts below leave it out the same way (they would differ by exactly it).
            $stock = $row->count === null ? null : (int) $row->count;
            if (! isset($skipped[(int) $row->id])) {
                $stocks[(int) $row->id] = $stock === null ? null : (string) $stock;
                if ($stock === null) {
                    $stockNull++;
                } elseif ($stock > 0) {
                    $stockPositive++;
                } else {
                    $stockZero++;
                }
            }

            $article = $this->blankToNull($row->sku);
            $articles[(int) $row->id] = $article;
            if ($article !== null) {
                $articleFilled++;
            }

            $barcode = $this->blankToNull($row->scanbarcode_barcode);
            $barcodes[(int) $row->id] = $barcode;
            if ($barcode !== null) {
                $barcodeFilled++;
            }

            if ((bool) $row->available) {
                $availableCount++;
            }

            $ruNames[(int) $row->id] = (string) $row->name;

            if (isset($ukNames[(int) $row->id])) {
                $expectedUkCount++;
            }
        }

        $report->check('condition=used (COUNT)', $expectedUsed, $owned()->where('condition', 'used')->count());
        $report->check('condition=new (COUNT)', $variants->count() - $expectedUsed, $owned()->where('condition', 'new')->count());

        $report->check('is_available=true (COUNT)', $availableCount, $owned()->where('is_available', true)->count());

        $reconciledStock = fn () => $owned()->whereNotIn('legacy_id', array_keys($skipped) ?: [0]);
        $report->check('stock > 0 (COUNT)', $stockPositive, $reconciledStock()->whereNotNull('stock')->where('stock', '>', 0)->count());
        $report->check('stock = 0 (COUNT)', $stockZero, $reconciledStock()->whereNotNull('stock')->where('stock', 0)->count());
        $report->check('stock IS NULL (COUNT)', $stockNull, $reconciledStock()->whereNull('stock')->count());

        $reconciledPrice = fn () => $owned()->whereNotIn('legacy_id', array_keys($skippedPrice) ?: [0]);
        $report->check('варіантів із заповненою price', $priceFilled, $reconciledPrice()->whereNotNull('price')->count());
        $report->check('сума price варіантів, грн', bcadd($priceSum, '0', 2), bcadd((string) $reconciledPrice()->sum('price'), '0', 2));

        $report->check('article заповнено (COUNT)', $articleFilled, $owned()->whereNotNull('article')->count());
        $report->check('barcode заповнено (COUNT)', $barcodeFilled, $owned()->whereNotNull('barcode')->count());

        $variantRow = fn (int $legacyId) => DB::table('catalogue_product_variants')->where('legacy_id', $legacyId);
        $this->checkText($report, 'article', $articles, $variantRow, 'article', $owned());
        $this->checkText($report, 'barcode', $barcodes, $variantRow, 'barcode', $owned());

        // Row by row, not just by count and sum — see `checkValues()`.
        $this->checkValues($report, 'price', $prices, 'price');
        $this->checkValues($report, 'condition', $conditions, 'condition');
        $this->checkValues($report, 'is_available', $availability, 'is_available');
        $this->checkValues($report, 'stock', $stocks, 'stock');
        $report->info($this->ownedLine('price', count($prices), $variants->count(), $skippedPrice));
        $report->info($this->ownedLine('stock', count($stocks), $variants->count(), $skipped));

        $report->check(
            'catalogue_variant_translations, locale=ru (COUNT)',
            count($ruNames),
            $ownedTranslations()->where('t.locale', 'ru')->count(),
        );
        $translationRow = fn (int $legacyId) => DB::table('catalogue_variant_translations as t')
            ->join('catalogue_product_variants as v', 'v.id', '=', 't.catalogue_product_variant_id')
            ->where('v.legacy_id', $legacyId)
            ->where('t.locale', 'ru');
        $this->checkText($report, 'name, ru', $ruNames, $translationRow, 't.name', $ownedTranslations()->where('t.locale', 'ru'));

        $expectedUk = [];
        foreach ($variants as $row) {
            $ukName = $ukNames[(int) $row->id] ?? null;
            if ($ukName !== null) {
                $expectedUk[(int) $row->id] = $ukName;
            }
        }
        $report->check(
            'catalogue_variant_translations, locale=uk (COUNT)',
            count($expectedUk),
            $ownedTranslations()->where('t.locale', 'uk')->count(),
        );
        $translationUkRow = fn (int $legacyId) => DB::table('catalogue_variant_translations as t')
            ->join('catalogue_product_variants as v', 'v.id', '=', 't.catalogue_product_variant_id')
            ->where('v.legacy_id', $legacyId)
            ->where('t.locale', 'uk');
        $this->checkText($report, 'name, uk', $expectedUk, $translationUkRow, 't.name', $ownedTranslations()->where('t.locale', 'uk'));

        $this->reportUnowned($report);
    }

    /**
     * P-517/P-527: how many variants of a column the comparison took, and how many it left out because a
     * price-list application owns them - with the runs behind it, so the exception is named, not silent.
     *
     * @param  array<int, array{run_id: int, at: string, used: bool}>  $skipped  legacy id => the run
     */
    private function ownedLine(string $column, int $compared, int $total, array $skipped): string
    {
        $line = sprintf('%s: звірено %d із %d', $column, $compared, $total);
        if ($skipped === []) {
            return $line;
        }

        $runs = [];
        foreach ($skipped as $word) {
            $runs[$word['run_id']] = '#'.$word['run_id'].' від '.date('d.m', (int) strtotime($word['at']));
        }
        ksort($runs);
        $line .= sprintf(', %d пропущено — їх змінив прогін синхронізації %s', count($skipped), implode(', ', $runs));
        $used = count(array_filter($skipped, fn (array $word): bool => $word['used']));

        return $line.($used === 0 ? '' : sprintf(' (з них ціна вживаного: %d)', $used));
    }

    private function reportUnowned(ReconciliationReport $report): void
    {
        $count = DB::table('catalogue_product_variants')->whereNull('legacy_id')->count();

        if ($count > 0) {
            $report->info(sprintf('  рядків поза ETL (legacy_id IS NULL), не звіряються: %d', $count));
        }
    }

    /**
     * @param  Collection<int, object{sku_id:int, count:int}>  $warehouseStockRows
     * @param  array<int, int>  $supplierBySku
     * @param  Collection<int, object>  $variants
     * @param  Collection<int, object>  $suppliers
     */
    private function checkStocks(
        ReconciliationReport $report,
        Collection $warehouseStockRows,
        array $supplierBySku,
        Collection $variants,
        Collection $suppliers,
    ): void {
        $report->info('-- Запас --');

        $variantLegacyIds = $variants->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $supplierLegacyIds = $suppliers->pluck('id')->map(fn ($id) => (int) $id)->flip();

        // "В магазине" (shop_stock=1) and the warehouse rows unlinked to any
        // supplier run (shop_stock=2, sku_id absent from shop_stocksync_item)
        // are legacy's own-stock placeholders — P-29/E-06 above. Neither is
        // reconciled here; only the supplier-linked warehouse rows are.
        // P-527: the supplier's rows a price-list application wrote (P-526) and which still hold what it wrote are
        // left out on BOTH sides - the legacy row of the same (SKU, supplier) is not their counterpart any more.
        $heldRows = SyncOwnedColumns::heldSupplierRows();
        $variantLegacy = DB::table('catalogue_product_variants')->whereIn('id', array_column($heldRows, 'variant_id') ?: [0])->pluck('legacy_id', 'id')->all();
        $supplierLegacy = DB::table('suppliers')->whereIn('id', array_column($heldRows, 'supplier_id') ?: [0])->pluck('legacy_id', 'id')->all();
        $heldLegacy = [];
        $heldRuns = [];
        foreach ($heldRows as $held) {
            $heldRuns[$held['run_id']] = '#'.$held['run_id'].' від '.date('d.m', (int) strtotime($held['at']));
            if (($variantLegacy[$held['variant_id']] ?? null) !== null && ($supplierLegacy[$held['supplier_id']] ?? null) !== null) {
                $heldLegacy[$variantLegacy[$held['variant_id']].':'.$supplierLegacy[$held['supplier_id']]] = true;
            }
        }
        ksort($heldRuns);

        $warehouseNonZero = $warehouseStockRows->filter(fn ($row) => (int) $row->count !== 0 && $variantLegacyIds->has((int) $row->sku_id));
        $warehouseSupplierCount = 0;
        $warehouseSupplierSum = 0;
        $warehouseUnlinkedCount = 0;
        $heldLegacyCount = 0;
        foreach ($warehouseNonZero as $row) {
            $supplierLegacyId = $supplierBySku[(int) $row->sku_id] ?? null;
            if ($supplierLegacyId !== null && $supplierLegacyIds->has($supplierLegacyId)) {
                if (isset($heldLegacy[$row->sku_id.':'.$supplierLegacyId])) {
                    $heldLegacyCount++;

                    continue;
                }
                $warehouseSupplierCount++;
                $warehouseSupplierSum += (int) $row->count;
            } else {
                $warehouseUnlinkedCount++;
            }
        }

        $report->info(sprintf(
            'shop_stock=2 (Склад), ненульових рядків серед прокатних SKU: %d (постачальницьких: %d, непривʼязних: %d)',
            $warehouseNonZero->count(),
            $warehouseSupplierCount + $heldLegacyCount,
            $warehouseUnlinkedCount,
        ));

        $reconciled = fn () => DB::table('catalogue_variant_supplier_stocks as vs')->when(
            $heldRows !== [],
            fn ($query) => $query->whereNotIn(DB::raw('CONCAT(vs.catalogue_product_variant_id, ":", vs.supplier_id)'), array_map(fn (array $held): string => $held['variant_id'].':'.$held['supplier_id'], $heldRows)),
        );
        $report->check('catalogue_variant_supplier_stocks (COUNT)', $warehouseSupplierCount, $reconciled()->count());
        $report->check('сума quantity, наявність у постачальника', $warehouseSupplierSum, (int) $reconciled()->sum('vs.quantity'));
        $report->info(sprintf('catalogue_variant_supplier_stocks: звірено %d із %d', $warehouseSupplierCount, $warehouseSupplierCount + $heldLegacyCount).($heldRows === [] ? '' : sprintf(
            ', %d пропущено — їх змінив прогін синхронізації %s',
            count($heldRows),
            implode(', ', $heldRuns),
        )));

        // P-29: own stock (`catalogue_variant_stocks`) is not reconciled —
        // see the class docblock for why. This is information, not a check:
        // there is no legacy expectation to compare against, only a count so
        // a future non-zero value is visible rather than silent — the same
        // pattern as `CatalogueReconciler::reportUnowned()`.
        $report->info(sprintf(
            'catalogue_variant_stocks (COUNT), інформаційно — власний запас не переноситься (E-06): %d',
            DB::table('catalogue_variant_stocks')->count(),
        ));
    }

    /**
     * Same as `CatalogueReconciler::checkText()`: `LIKE BINARY` because the
     * app collation is diacritic-insensitive (CLAUDE.md).
     *
     * @param  array<int, ?string>  $expected
     * @param  Closure(int): Builder  $row
     */
    private function checkText(
        ReconciliationReport $report,
        string $label,
        array $expected,
        Closure $row,
        string $column,
        Builder $scope,
    ): void {
        $legacyLength = 0;
        $mismatches = [];

        foreach ($expected as $legacyId => $value) {
            $legacyLength += $value === null ? 0 : mb_strlen($value);

            $query = $row($legacyId);
            $matches = $value === null
                ? $query->whereNull($column)->exists()
                : $query->whereRaw("{$column} LIKE BINARY ?", [$this->escapeLike($value)])->exists();

            if (! $matches) {
                $mismatches[] = $legacyId;
            }
        }

        $appLength = (int) $scope->sum(DB::raw("CHAR_LENGTH({$column})"));

        $report->check("{$label}: сума довжин", $legacyLength, $appLength);
        $report->check("{$label}: значень збігається", count($expected), count($expected) - count($mismatches));
        if ($mismatches !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $mismatches));
        }
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }

    /**
     * Row-by-row comparison of one scalar column, keyed by `legacy_id`.
     *
     * Counts and sums alone do not catch a swap: move a price from one
     * variant to another and both stay identical. `article`, `barcode` and
     * the names were already compared row by row through `checkText()`;
     * `price`, `condition` and `is_available` were not, and that gap was
     * found on review of `P-15` (2026-09-25), which had removed the
     * derived-price cross-check that used to catch it indirectly.
     *
     * Values are compared as strings so a float never decides equality.
     *
     * @param  array<int, string|null>  $expected  legacy_id => expected value
     */
    private function checkValues(ReconciliationReport $report, string $label, array $expected, string $column): void
    {
        $actual = DB::table('catalogue_product_variants')
            ->whereNotNull('legacy_id')
            ->pluck($column, 'legacy_id')
            ->all();

        $mismatches = [];

        foreach ($expected as $legacyId => $value) {
            if (! array_key_exists($legacyId, $actual)) {
                $mismatches[] = $legacyId;

                continue;
            }

            $stored = $actual[$legacyId];
            $stored = $stored === null ? null : (string) $stored;

            if ($stored !== $value) {
                $mismatches[] = $legacyId;
            }
        }

        $report->check("{$label}: значень збігається", count($expected), count($expected) - count($mismatches));
        if ($mismatches !== []) {
            $report->info('  розбіжність, legacy_id: '.implode(', ', $mismatches));
        }
    }

    private function money(mixed $value): string
    {
        return bcadd((string) $value, '0', 2);
    }

    private function blankToNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
