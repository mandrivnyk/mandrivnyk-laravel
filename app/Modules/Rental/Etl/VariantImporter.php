<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Legacy\Etl\VanishedFromSource;
use App\Modules\Rental\Enums\VariantCondition;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductVariant;
use App\Modules\Rental\Models\CatalogueVariantSupplierStock;
use App\Modules\Rental\Models\CatalogueVariantTranslation;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Sync\AppliedStock;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `rental:catalogue:variants:import` — docs/tasks/E-06-product-variants-etl.md.
 *
 * Idempotent the same way `CatalogueImporter` is: every write is an
 * `updateOrCreate` keyed by `legacy_id` (variants, suppliers) or by the
 * unique pair the schema already enforces (translations: `(variant_id,
 * locale)`; own stock: `(variant_id, location_id)`; supplier stock:
 * `(variant_id, supplier_id)`). Own/supplier stock carry no `legacy_id` at
 * all (P-14 decided that; see those tables' migrations) — a run always
 * recomputes the same classification from the same legacy rows, so
 * `updateOrCreate` on the natural key is sufficient, same reasoning as
 * `CatalogueImporter`'s pivot `sync()`.
 *
 * Runs after `rental:catalogue:import`: it resolves each variant's
 * `catalogue_product_id` by looking up `CatalogueProduct.legacy_id`, and
 * each stock row's location by `locations.code` (`shop`, `storage` —
 * `storage` is expected to already exist, seeded by `LocationSeeder`, not
 * created here — CLAUDE.md: locations are reference data the ETL does not
 * own).
 *
 * Also fills `catalogue_products.main_variant_id` (P-34,
 * docs/tasks/P-34-main-variant.md), last, once `importVariants()` has built
 * the full legacy-sku-id => variant-id map — see `importMainVariants()`.
 */
class VariantImporter
{
    public function __construct(private readonly LegacyVariantSource $legacy) {}

    /**
     * @param  bool  $pruneStale  P-331: remove the variants the source no longer has. Off by default:
     *                            a variant on a published card is something a buyer sees, so removing
     *                            it waits for the owner's word. Off, they are named in the summary.
     */
    public function import(bool $pruneStale = false): VariantImportSummary
    {
        $summary = new VariantImportSummary;

        DB::transaction(function () use ($summary, $pruneStale) {
            $supplierIdMap = $this->importSuppliers($summary);
            $variantIdMap = $this->importVariants($summary);
            $this->importStocks($summary, $variantIdMap, $supplierIdMap);
            $this->importMainVariants($summary, $variantIdMap);
            $this->handleVanished($summary, $variantIdMap, $pruneStale);
            $this->handleVanishedSuppliers($summary, $supplierIdMap, $pruneStale);
        });

        return $summary;
    }

    /**
     * @return array<int, int> legacy shop_stocksync_supplier.id => suppliers.id
     */
    private function importSuppliers(VariantImportSummary $summary): array
    {
        $map = [];

        foreach ($this->legacy->suppliers() as $row) {
            $supplier = Supplier::updateOrCreate(
                ['legacy_id' => (int) $row->id],
                [
                    'code' => $row->code,
                    'name' => $row->name,
                    'is_active' => (bool) $row->enabled,
                ],
            );
            $map[(int) $row->id] = $supplier->id;
            $summary->suppliersImported++;
        }

        return $map;
    }

    /**
     * @return array<int, int> legacy shop_product_skus.id => catalogue_product_variants.id
     */
    private function importVariants(VariantImportSummary $summary): array
    {
        $ukNames = $this->legacy->variantUkNames();
        $productIdByLegacyId = CatalogueProduct::whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        $variantIdMap = [];

        // P-517: the stock below always comes from the legacy, and the legacy has no price-list work in it.
        // So a variant a price-list application set the stock of and whose stock the legacy would change is
        // COUNTED, and the command says it aloud: restoring dev must not erase the sync silently.
        $bySync = DB::table('catalogue_product_variants')
            ->whereIn('id', array_keys(AppliedStock::lastByVariant()) ?: [0])
            ->whereNotNull('legacy_id')
            ->pluck('stock', 'legacy_id')
            ->all();

        foreach ($this->legacy->variants() as $row) {
            $productId = $productIdByLegacyId[(int) $row->product_id] ?? null;
            if ($productId === null) {
                // Every row here comes from a join against shop_prokat, so
                // this should not happen given today's data; guarded
                // rather than assumed, so a legacy/app drift fails loudly
                // instead of orphaning a variant.
                throw new RuntimeException(
                    "VariantImporter: shop_product_skus.id={$row->id} belongs to legacy product ".
                    "{$row->product_id}, which has no catalogue_products row. Run rental:catalogue:import first."
                );
            }

            $condition = LegacyUsedPricePolicy::matchesUsedLabel($row->name, $row->sku)
                ? VariantCondition::Used
                : VariantCondition::New;

            if (array_key_exists((int) $row->id, $bySync)
                && $bySync[(int) $row->id] !== ($row->count === null ? null : (int) $row->count)) {
                $summary->syncedStocksOverwritten++;
            }

            $variant = CatalogueProductVariant::updateOrCreate(
                ['legacy_id' => (int) $row->id],
                [
                    'catalogue_product_id' => $productId,
                    'condition' => $condition,
                    'article' => $this->blankToNull($row->sku),
                    'barcode' => $this->blankToNull($row->scanbarcode_barcode),
                    'price' => (float) $row->price > 0 ? $row->price : null,
                    'is_available' => (bool) $row->available,
                    // P-483: NULL stays NULL (a used piece, stock not kept); a number is a new variant's gate.
                    'stock' => $row->count === null ? null : (int) $row->count,
                    'sort' => (int) $row->sort,
                ],
            );
            $variantIdMap[(int) $row->id] = $variant->id;
            $summary->variantsImported++;

            // ru: always, straight from shop_product_skus.name — no
            // fallback, same as the uk rule below has none (E-06: "якщо
            // української немає — рядка з locale='uk' просто не створюй,
            // як і для товарів").
            CatalogueVariantTranslation::updateOrCreate(
                ['catalogue_product_variant_id' => $variant->id, 'locale' => 'ru'],
                ['name' => (string) $row->name],
            );
            $summary->variantTranslationsRu++;

            $ukName = $ukNames[(int) $row->id] ?? null;
            if ($ukName !== null) {
                CatalogueVariantTranslation::updateOrCreate(
                    ['catalogue_product_variant_id' => $variant->id, 'locale' => 'uk'],
                    ['name' => $ukName],
                );
                $summary->variantTranslationsUk++;
            }
        }

        return $variantIdMap;
    }

    /**
     * @param  array<int, int>  $variantIdMap  legacy shop_product_skus.id => catalogue_product_variants.id
     * @param  array<int, int>  $supplierIdMap  legacy shop_stocksync_supplier.id => suppliers.id
     */
    private function importStocks(VariantImportSummary $summary, array $variantIdMap, array $supplierIdMap): void
    {
        // Our own stock is NOT imported at all — E-06, "Виправлено
        // 2026-09-25 після ревʼю". The first run of this importer carried
        // it over and thereby proved there was nothing to carry: 24 of the
        // 27 rows it filed as ours held exactly 100, and "В магазине" held
        // 10000 and 976. Those are a supplier's "plenty in stock"
        // placeholder and a stray, not a count — the balances were never
        // kept. `catalogue_variant_stocks` stays empty until a human starts
        // keeping them; an invented number is worse than an empty column
        // because it looks like data.
        //
        // "Склад" (shop_stock.id = 2) is mixed: a row whose sku_id was ever
        // matched by a price-sync run belongs to that run's supplier (the
        // most recent one). A row no run ever touched goes nowhere — it is
        // only counted, so the report can say how much was left behind.
        $supplierBySku = $this->legacy->warehouseSupplierBySku();

        foreach ($this->legacy->warehouseStockRows() as $row) {
            if ((int) $row->count === 0) {
                continue;
            }

            $variantId = $variantIdMap[(int) $row->sku_id] ?? null;
            if ($variantId === null) {
                continue;
            }

            $supplierLegacyId = $supplierBySku[(int) $row->sku_id] ?? null;

            if ($supplierLegacyId !== null) {
                $supplierId = $supplierIdMap[$supplierLegacyId] ?? null;
                if ($supplierId === null) {
                    // A sku_id was matched by a supplier run whose
                    // shop_stocksync_supplier row is not among suppliers()
                    // — should not happen (both come from the same legacy
                    // database), guarded rather than assumed.
                    throw new RuntimeException(
                        "VariantImporter: shop_stocksync_item points at supplier legacy_id={$supplierLegacyId}, ".
                        'which has no matching shop_stocksync_supplier row.'
                    );
                }

                CatalogueVariantSupplierStock::updateOrCreate(
                    ['catalogue_product_variant_id' => $variantId, 'supplier_id' => $supplierId],
                    ['quantity' => (int) $row->count],
                );
                $summary->supplierStockRowsImported++;
            } else {
                $summary->warehouseRowsWithoutSupplier++;
            }
        }
    }

    /**
     * P-34, docs/tasks/P-34-main-variant.md: `catalogue_products.main_variant_id`
     * from `shop_product.sku_id`. Runs last, after `$variantIdMap` is
     * complete — the whole reason this lives in `VariantImporter` rather
     * than `CatalogueImporter`: `rental:catalogue:import` runs before any
     * variant exists, so it has nothing to point `main_variant_id` at yet
     * (see the migration's docblock).
     *
     * Written unconditionally on every run, the same idiom `CatalogueImporter`
     * uses for `slug`/`video_url`: every one of the 201 products is visited,
     * and a product no longer resolving to a variant (its own sku deleted,
     * or the sku_id itself cleared in legacy) is reset to NULL rather than
     * left holding a stale id from an earlier run.
     *
     * @param  array<int, int>  $variantIdMap  legacy shop_product_skus.id => catalogue_product_variants.id
     */
    private function importMainVariants(VariantImportSummary $summary, array $variantIdMap): void
    {
        $mainSkuIds = $this->legacy->mainSkuIds();

        foreach (CatalogueProduct::whereNotNull('legacy_id')->get(['id', 'legacy_id']) as $product) {
            $skuId = $mainSkuIds[(int) $product->legacy_id] ?? null;
            $variantId = $skuId !== null ? ($variantIdMap[$skuId] ?? null) : null;

            CatalogueProduct::where('id', $product->id)->update(['main_variant_id' => $variantId]);

            if ($variantId !== null) {
                $summary->mainVariantsLinked++;
            } elseif ($skuId !== null) {
                // sku_id was filled but did not resolve — the dangling
                // reference case (P-34), not simply "no sku_id at all".
                $summary->mainVariantsDangling[] = (int) $product->legacy_id;
            }
        }
    }

    /**
     * P-331, the rule in {@see VanishedFromSource}: a variant of ours whose SKU the source no longer
     * gives is named by `legacy_id` on every run. Variants are a copy of the source, so they are the
     * kind of row that may be removed, but only when nothing refers to them or was spent on them:
     * an order line, a variant-scoped attribute value, an own stock row or a gallery pick keeps the
     * variant and puts its `legacy_id` in `vanishedVariantsBlocked`. Runs after `importMainVariants()`,
     * which has already cleared `main_variant_id` on every product that pointed at a vanished one.
     *
     * @param  array<int, int>  $variantIdMap  legacy shop_product_skus.id => catalogue_product_variants.id
     */
    private function handleVanished(VariantImportSummary $summary, array $variantIdMap, bool $pruneStale): void
    {
        $ours = CatalogueProductVariant::whereNotNull('legacy_id')->get(['id', 'legacy_id', 'catalogue_product_id']);
        $summary->vanishedVariants = VanishedFromSource::ids($ours->pluck('legacy_id'), array_keys($variantIdMap));
        if ($summary->vanishedVariants === []) {
            return;
        }

        $gone = $ours->whereIn('legacy_id', $summary->vanishedVariants);
        $productIds = $gone->pluck('catalogue_product_id')->unique()->all();
        $summary->vanishedVariantProducts = count($productIds);
        $summary->vanishedVariantPublishedProducts = CatalogueProduct::whereIn('id', $productIds)->where('is_published', true)->count();

        if (! $pruneStale) {
            return;
        }

        foreach ($gone as $variant) {
            $heldBy = $this->heldBy($variant->id);
            if ($heldBy !== []) {
                $summary->vanishedVariantsBlocked[(int) $variant->legacy_id] = $heldBy;

                continue;
            }
            $variant->delete();
            $summary->vanishedVariantsPruned++;
        }
    }

    /**
     * P-418, the same rule as for variants ({@see VanishedFromSource}): a supplier of ours whose
     * `shop_stocksync_supplier` row the source no longer has is named by `legacy_id` on every run.
     * A supplier is a copy of the source, so it may be removed, but only when nothing refers to it:
     * a supplier stock row keeps it (`catalogue_variant_supplier_stocks.supplier_id`, the one foreign
     * key onto `suppliers`). Removal waits for the same `--prune-stale` word as variants.
     *
     * @param  array<int, int>  $supplierIdMap  legacy shop_stocksync_supplier.id => suppliers.id
     */
    private function handleVanishedSuppliers(VariantImportSummary $summary, array $supplierIdMap, bool $pruneStale): void
    {
        $ours = Supplier::whereNotNull('legacy_id')->get(['id', 'legacy_id', 'name']);
        $summary->vanishedSuppliers = VanishedFromSource::ids($ours->pluck('legacy_id'), array_keys($supplierIdMap));
        if ($summary->vanishedSuppliers === [] || ! $pruneStale) {
            return;
        }

        foreach ($ours->whereIn('legacy_id', $summary->vanishedSuppliers) as $supplier) {
            if (DB::table('catalogue_variant_supplier_stocks')->where('supplier_id', $supplier->id)->exists()) {
                $summary->vanishedSuppliersBlocked[(int) $supplier->legacy_id] = ['catalogue_variant_supplier_stocks'];

                continue;
            }
            $supplier->delete();
            $summary->vanishedSuppliersPruned++;
            $summary->vanishedSuppliersPrunedNames[(int) $supplier->legacy_id] = (string) $supplier->name;
        }
    }

    /**
     * What keeps a variant from being removed. Translations and supplier stock are the import's own
     * copy of the same SKU and go with it (ON DELETE CASCADE).
     *
     * @return list<string> table names, empty = free to remove
     */
    private function heldBy(int $variantId): array
    {
        $held = [];
        foreach ([
            'order_items' => 'catalogue_product_variant_id',
            'catalogue_attribute_values' => 'catalogue_product_variant_id',
            'catalogue_variant_stocks' => 'catalogue_product_variant_id',
            'catalogue_variant_image' => 'catalogue_product_variant_id',
        ] as $table => $column) {
            if (DB::table($table)->where($column, $variantId)->exists()) {
                $held[] = $table;
            }
        }

        return $held;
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
