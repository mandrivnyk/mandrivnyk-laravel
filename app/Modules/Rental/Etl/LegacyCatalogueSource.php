<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Collection;

/**
 * What `CatalogueImporter` and `CatalogueReconciler` need from the legacy
 * `prokat` database. Extracted as an interface so tests can swap in fixture
 * data instead of a real `legacy_prokat` connection — CLAUDE.md: "Тести не
 * ходять у легасі-базу: перетворення перевіряються на фікстурах."
 * `LegacyCatalogueRepository` is the real, read-only implementation.
 */
interface LegacyCatalogueSource
{
    /**
     * Rows: id, parent_id, name, status. `parent_id = 0` means root.
     */
    public function categories(): Collection;

    /**
     * uk_UA category names keyed by legacy shop_category.id.
     *
     * @return array<int, string>
     */
    public function categoryUkNames(): array;

    /**
     * Rows: prokat_id, product_id, enabled, prokat_name, prokat_description,
     * prokat_extra_info, deposit_price, minimum_rental_days_override,
     * weekend_mode, maximum_quantity, buffer_days, price_1..price_14,
     * price_next, category_id, url, product_name, product_description,
     * product_summary, product_status, product_price (shop_product.price,
     * E-02: rental_products.price).
     */
    public function products(): Collection;

    /**
     * uk_UA product text keyed by subtype then legacy shop_product.id.
     * Subtypes: name, prokat_name, description, prokat_description,
     * summary, prokat_extra_info.
     *
     * @return array<string, array<int, string>>
     */
    public function productUkTexts(): array;

    /**
     * SKU codes (`shop_product_skus.sku`) of the rental products, keyed by
     * legacy shop_product.id, in SKU id order. A product with no SKU rows
     * has no key.
     *
     * @return array<int, list<string>>
     */
    public function productSkuCodes(): array;

    /**
     * SKU rows needed for the "used" (б/у) price rule —
     * `shopProkatPurchaseOfferPolicy::usedPriceFromSkus()` (E-02:
     * docs/tasks/E-02-rental-prices-etl.md) — keyed by legacy
     * shop_product.id, in SKU id order. A product with no SKU rows has no
     * key. Fields: name, sku, price, available (`shop_product_skus`
     * columns of the same names).
     *
     * @return array<int, list<object{name: ?string, sku: ?string, price: mixed, available: mixed}>>
     */
    public function productUsedPriceSkus(): array;

    public function storeProductTotal(): int;

    /**
     * Rows: id, status — shop_product rows with no shop_prokat configuration.
     */
    public function storeOnlyProducts(): Collection;
}
