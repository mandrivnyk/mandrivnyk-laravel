<?php

namespace App\Modules\Rental\Etl;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `rental:catalogue:variants:verify` — docs/tasks/E-06-product-variants-etl.md,
 * "Готово, коли". Every expectation is rebuilt from the legacy database by
 * the card's own rules, never trusted from what the importer wrote —
 * same discipline as `CatalogueReconciler`.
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
        $shopStockRows = $this->legacy->shopStockRows();
        $warehouseStockRows = $this->legacy->warehouseStockRows();
        $supplierBySku = $this->legacy->warehouseSupplierBySku();

        $this->checkSuppliers($report, $suppliers);
        $this->checkVariants($report, $variants, $ukNames);
        $this->checkStocks($report, $shopStockRows, $warehouseStockRows, $supplierBySku, $variants, $suppliers);
        $this->checkDerivedPrices($report);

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
        $report->check('catalogue_product_variants (COUNT)', $variants->count(), DB::table('catalogue_product_variants')->whereNotNull('legacy_id')->count());

        $expectedUsed = 0;
        $priceSum = '0';
        $priceFilled = 0;
        $articleFilled = 0;
        $barcodeFilled = 0;
        $availableCount = 0;
        $ruNames = [];
        $articles = [];
        $barcodes = [];
        $expectedUkCount = 0;

        foreach ($variants as $row) {
            $used = LegacyUsedPricePolicy::matchesUsedLabel($row->name, $row->sku);
            if ($used) {
                $expectedUsed++;
            }

            $price = (float) $row->price;
            if ($price > 0) {
                $priceFilled++;
                $priceSum = bcadd($priceSum, $this->money($row->price), 2);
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

        $report->check('condition=used (COUNT)', $expectedUsed, DB::table('catalogue_product_variants')->where('condition', 'used')->count());
        $report->check('condition=new (COUNT)', $variants->count() - $expectedUsed, DB::table('catalogue_product_variants')->where('condition', 'new')->count());

        $report->check('is_available=true (COUNT)', $availableCount, DB::table('catalogue_product_variants')->where('is_available', true)->count());

        $report->check('варіантів із заповненою price', $priceFilled, DB::table('catalogue_product_variants')->whereNotNull('price')->count());
        $report->check('сума price варіантів, грн', bcadd($priceSum, '0', 2), bcadd((string) DB::table('catalogue_product_variants')->sum('price'), '0', 2));

        $report->check('article заповнено (COUNT)', $articleFilled, DB::table('catalogue_product_variants')->whereNotNull('article')->count());
        $report->check('barcode заповнено (COUNT)', $barcodeFilled, DB::table('catalogue_product_variants')->whereNotNull('barcode')->count());

        $variantRow = fn (int $legacyId) => DB::table('catalogue_product_variants')->where('legacy_id', $legacyId);
        $this->checkText($report, 'article', $articles, $variantRow, 'article', DB::table('catalogue_product_variants'));
        $this->checkText($report, 'barcode', $barcodes, $variantRow, 'barcode', DB::table('catalogue_product_variants'));

        $report->check(
            'catalogue_variant_translations, locale=ru (COUNT)',
            count($ruNames),
            DB::table('catalogue_variant_translations')->where('locale', 'ru')->count(),
        );
        $translationRow = fn (int $legacyId) => DB::table('catalogue_variant_translations as t')
            ->join('catalogue_product_variants as v', 'v.id', '=', 't.catalogue_product_variant_id')
            ->where('v.legacy_id', $legacyId)
            ->where('t.locale', 'ru');
        $this->checkText($report, 'name, ru', $ruNames, $translationRow, 't.name', DB::table('catalogue_variant_translations as t')->where('t.locale', 'ru'));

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
            DB::table('catalogue_variant_translations')->where('locale', 'uk')->count(),
        );
        $translationUkRow = fn (int $legacyId) => DB::table('catalogue_variant_translations as t')
            ->join('catalogue_product_variants as v', 'v.id', '=', 't.catalogue_product_variant_id')
            ->where('v.legacy_id', $legacyId)
            ->where('t.locale', 'uk');
        $this->checkText($report, 'name, uk', $expectedUk, $translationUkRow, 't.name', DB::table('catalogue_variant_translations as t')->where('t.locale', 'uk'));

        $report->check('варіантів без legacy_id (мають бути 0)', 0, DB::table('catalogue_product_variants')->whereNull('legacy_id')->count());
    }

    /**
     * @param  Collection<int, object{sku_id:int, count:int}>  $shopStockRows
     * @param  Collection<int, object{sku_id:int, count:int}>  $warehouseStockRows
     * @param  array<int, int>  $supplierBySku
     * @param  Collection<int, object>  $variants
     * @param  Collection<int, object>  $suppliers
     */
    private function checkStocks(
        ReconciliationReport $report,
        Collection $shopStockRows,
        Collection $warehouseStockRows,
        array $supplierBySku,
        Collection $variants,
        Collection $suppliers,
    ): void {
        $report->info('-- Запас --');

        $variantLegacyIds = $variants->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $supplierLegacyIds = $suppliers->pluck('id')->map(fn ($id) => (int) $id)->flip();

        $shopNonZero = $shopStockRows->filter(fn ($row) => (int) $row->count !== 0 && $variantLegacyIds->has((int) $row->sku_id));
        $ownQuantitySum = 0;
        $ownRowCount = 0;
        $supplierQuantitySum = 0;
        $supplierRowCount = 0;

        foreach ($shopNonZero as $row) {
            $ownRowCount++;
            $ownQuantitySum += (int) $row->count;
        }

        $warehouseNonZero = $warehouseStockRows->filter(fn ($row) => (int) $row->count !== 0 && $variantLegacyIds->has((int) $row->sku_id));
        $warehouseOwnCount = 0;
        $warehouseOwnSum = 0;
        $warehouseSupplierCount = 0;
        $warehouseSupplierSum = 0;
        foreach ($warehouseNonZero as $row) {
            $supplierLegacyId = $supplierBySku[(int) $row->sku_id] ?? null;
            if ($supplierLegacyId !== null && $supplierLegacyIds->has($supplierLegacyId)) {
                $warehouseSupplierCount++;
                $warehouseSupplierSum += (int) $row->count;
            } else {
                $warehouseOwnCount++;
                $warehouseOwnSum += (int) $row->count;
            }
        }

        $ownRowCount += $warehouseOwnCount;
        $ownQuantitySum += $warehouseOwnSum;
        $supplierRowCount += $warehouseSupplierCount;
        $supplierQuantitySum += $warehouseSupplierSum;

        $report->info(sprintf(
            'shop_stock=1 (В магазине), ненульових рядків серед прокатних SKU: %d',
            $shopNonZero->count(),
        ));
        $report->info(sprintf(
            'shop_stock=2 (Склад), ненульових рядків серед прокатних SKU: %d (постачальницьких: %d, наших: %d)',
            $warehouseNonZero->count(),
            $warehouseSupplierCount,
            $warehouseOwnCount,
        ));

        $report->check('catalogue_variant_stocks (COUNT)', $ownRowCount, DB::table('catalogue_variant_stocks')->count());
        $report->check('сума quantity, наш запас', $ownQuantitySum, (int) DB::table('catalogue_variant_stocks')->sum('quantity'));

        $report->check('catalogue_variant_supplier_stocks (COUNT)', $supplierRowCount, DB::table('catalogue_variant_supplier_stocks')->count());
        $report->check('сума quantity, наявність у постачальника', $supplierQuantitySum, (int) DB::table('catalogue_variant_supplier_stocks')->sum('quantity'));

        $shopLocationId = DB::table('locations')->where('code', 'shop')->value('id');
        $storageLocationId = DB::table('locations')->where('code', 'storage')->value('id');
        $report->check(
            'catalogue_variant_stocks у локації shop (COUNT)',
            $shopNonZero->count(),
            $shopLocationId !== null ? DB::table('catalogue_variant_stocks')->where('location_id', $shopLocationId)->count() : -1,
        );
        $report->check(
            'catalogue_variant_stocks у локації storage (COUNT)',
            $warehouseOwnCount,
            $storageLocationId !== null ? DB::table('catalogue_variant_stocks')->where('location_id', $storageLocationId)->count() : -1,
        );
    }

    /**
     * E-06, "Перехресна перевірка, заради якої варто робити саме так":
     * `catalogue_products.used_price`/`.price` must equal the minimum
     * variant price of the matching condition — computed from scratch
     * against the app's own variant rows (not against the legacy read),
     * because this check exists to catch a mistranslation *inside* this
     * ETL, not a mismatch against legacy.
     */
    private function checkDerivedPrices(ReconciliationReport $report): void
    {
        $report->info('-- Похідні ціни товару --');

        $rows = DB::table('catalogue_products as p')
            ->select([
                'p.id', 'p.legacy_id', 'p.price', 'p.used_price',
                DB::raw('(SELECT MIN(v.price) FROM catalogue_product_variants v WHERE v.catalogue_product_id = p.id AND v.condition = \'new\') as derived_price'),
                DB::raw('(SELECT MIN(v.price) FROM catalogue_product_variants v WHERE v.catalogue_product_id = p.id AND v.condition = \'used\') as derived_used_price'),
            ])
            ->whereNotNull('p.legacy_id')
            ->get();

        $usedMismatches = [];
        $priceMismatches = [];

        foreach ($rows as $row) {
            $actualUsed = $row->used_price !== null ? $this->money($row->used_price) : null;
            $derivedUsed = $row->derived_used_price !== null ? $this->money($row->derived_used_price) : null;
            if ($actualUsed !== $derivedUsed) {
                $usedMismatches[] = $row->legacy_id;
            }

            $actualPrice = $row->price !== null ? $this->money($row->price) : null;
            $derivedPrice = $row->derived_price !== null ? $this->money($row->derived_price) : null;
            if ($actualPrice !== $derivedPrice) {
                $priceMismatches[] = $row->legacy_id;
            }
        }

        sort($usedMismatches);
        sort($priceMismatches);

        $report->check('used_price = MIN(variant.price WHERE condition=used): збігається', count($rows), count($rows) - count($usedMismatches));
        if ($usedMismatches !== []) {
            $report->info('  розбіжність used_price, legacy_id: '.implode(', ', $usedMismatches));
        }

        // price is allowed to differ — E-05 (paused) took catalogue_products.price
        // from shop_product.price (the main SKU), not from the minimum new-variant
        // price; the card expects and asks to count this, not to force it to zero.
        $report->info(sprintf(
            'price != MIN(variant.price WHERE condition=new), очікувана розбіжність (E-05): %d, legacy_id: %s',
            count($priceMismatches),
            implode(', ', $priceMismatches),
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
