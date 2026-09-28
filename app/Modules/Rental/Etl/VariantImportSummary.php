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
}
