<?php

namespace App\Modules\Rental\Etl;

/**
 * Plain result object for `rental:catalogue:variants:import` — counts
 * only, no personal data (CLAUDE.md, same rule as `ImportSummary`).
 */
class VariantImportSummary
{
    public int $suppliersImported = 0;

    public int $variantsImported = 0;

    public int $variantTranslationsRu = 0;

    public int $variantTranslationsUk = 0;

    /** P-517: variants a price-list application set the stock of, whose stock this run replaced with the legacy's. */
    public int $syncedStocksOverwritten = 0;

    /** Rows of legacy "Склад" no price-sync run ever claimed: counted, not imported (E-06). */
    public int $warehouseRowsWithoutSupplier = 0;

    public int $supplierStockRowsImported = 0;

    /** P-34, docs/tasks/P-34-main-variant.md: products whose main_variant_id got set. */
    public int $mainVariantsLinked = 0;

    /**
     * legacy_id of every product whose `shop_product.sku_id` was filled but
     * did not resolve to an imported variant — P-34's "висяче посилання": a
     * `shop_product_skus` row that no longer exists in legacy. Distinct from
     * a product with no `sku_id` at all, which is not a discrepancy and is
     * not listed here. `main_variant_id` stays NULL for both.
     *
     * @var list<int>
     */
    public array $mainVariantsDangling = [];

    /**
     * P-331: legacy_id of every variant of ours whose SKU the source no longer has, found by this
     * run (before any removal). Named by id so a drop in the source shows up the day it happens.
     *
     * @var list<int>
     */
    public array $vanishedVariants = [];

    public int $vanishedVariantProducts = 0;

    /** Of those products, how many are published: a buyer sees these variants on the product page. */
    public int $vanishedVariantPublishedProducts = 0;

    /** Removed by this run (`--prune-stale` only). */
    public int $vanishedVariantsPruned = 0;

    /**
     * Kept although vanished, because something refers to them: legacy_id => tables that hold them.
     *
     * @var array<int, list<string>>
     */
    public array $vanishedVariantsBlocked = [];

    /** Vanished variants still in our table after this run. */
    public function vanishedVariantsRemaining(): int
    {
        return count($this->vanishedVariants) - $this->vanishedVariantsPruned;
    }

    /**
     * P-418, the same rule for the suppliers this importer brings: legacy_id of every supplier of
     * ours whose `shop_stocksync_supplier` row the source no longer has, found before any removal.
     *
     * @var list<int>
     */
    public array $vanishedSuppliers = [];

    /** Removed by this run (`--prune-stale` only). */
    public int $vanishedSuppliersPruned = 0;

    /**
     * Kept although vanished, because something refers to them: legacy_id => tables that hold them.
     *
     * @var array<int, list<string>>
     */
    public array $vanishedSuppliersBlocked = [];

    /** Names of the suppliers removed by this run, by legacy_id: so a removal is never silent. */
    public array $vanishedSuppliersPrunedNames = [];

    public function vanishedSuppliersRemaining(): int
    {
        return count($this->vanishedSuppliers) - $this->vanishedSuppliersPruned;
    }
}
