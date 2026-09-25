<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;

/**
 * What `VariantImporter` and `VariantReconciler` need from the legacy
 * `prokat` database — E-06, docs/tasks/E-06-product-variants-etl.md.
 * `LegacyVariantRepository` is the real, read-only implementation;
 * `Tests\Support\Rental\FakeLegacyVariantSource` is the fixture stand-in
 * (CLAUDE.md: "Тести не ходять у легасі-базу").
 */
interface LegacyVariantSource
{
    /**
     * `shop_product_skus` of the 201 rental products already in
     * `catalogue_products` — **664 rows** (measured 2026-09-25). Fields:
     * id, product_id, name, sku, scanbarcode_barcode, price, available,
     * sort.
     *
     * @return Collection<int, object{id:int, product_id:int, name:?string, sku:?string, scanbarcode_barcode:?string, price:mixed, available:mixed, sort:int}>
     */
    public function variants(): Collection;

    /**
     * uk_UA variant names, `mylang` (type=product, subtype=`skuname_<sku
     * id>`), keyed by `shop_product_skus.id`, unscoped — every rental and
     * non-rental SKU that has one. Callers intersect against `variants()`
     * themselves, same reasoning as `LegacyCatalogueSource::categoryUkNames()`
     * (E-03).
     *
     * @return array<int, string>
     */
    public function variantUkNames(): array;

    /**
     * `shop_stocksync_supplier` rows — **6 rows** (measured 2026-09-25).
     * Fields: id, code, name, enabled.
     *
     * @return Collection<int, object{id:int, code:string, name:string, enabled:mixed}>
     */
    public function suppliers(): Collection;

    /**
     * `shop_product_stocks` rows at `shop_stock.id = 1` ("В магазине") for
     * rental SKUs, **unfiltered** — zero-quantity rows included, the
     * caller decides what counts (same "raw read, transform downstream"
     * shape as `LegacyCatalogueSource::productCategoryLinks()`). Fields:
     * sku_id, count.
     *
     * @return Collection<int, object{sku_id:int, count:int}>
     */
    public function shopStockRows(): Collection;

    /**
     * `shop_product_stocks` rows at `shop_stock.id = 2` ("Склад") for
     * rental SKUs, **unfiltered**. This warehouse is mixed — some rows are
     * written by supplier price-sync runs, some are ours — `warehouseSupplierBySku()`
     * is what tells them apart. Fields: sku_id, count.
     *
     * @return Collection<int, object{sku_id:int, count:int}>
     */
    public function warehouseStockRows(): Collection;

    /**
     * For every `shop_product_skus.id` that `shop_stocksync_item` ever
     * matched (any supplier, any run), the `shop_stocksync_supplier.id` of
     * its **most recent** run — E-06, "Наявність у постачальника":
     * "постачальник визначається за останнім запуском, у якому цей sku_id
     * трапився". A sku_id absent from this map never appeared in any
     * price-sync run at all, which is exactly the signal `warehouseStockRows()`
     * rows use to tell "our own stock" apart from "a supplier's". Unscoped
     * (not limited to rental SKUs) — same reasoning as `variantUkNames()`.
     *
     * @return array<int, int> shop_product_skus.id => shop_stocksync_supplier.id
     */
    public function warehouseSupplierBySku(): array;
}
