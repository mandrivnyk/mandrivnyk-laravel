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
     * Rows: id, parent_id, name, status, url (P-32,
     * docs/tasks/P-32-category-urls.md — the address segment,
     * `shop_category.url`, unchanged). `parent_id = 0` means root.
     *
     * Scoped to the rental branches only — descendants of the eight legacy
     * root ids the E-03 card lists explicitly (63, 64, 65, 53, 66, 67, 68,
     * 12), **75 rows** (measured 2026-09-24). The other 43 categories under
     * `shop_category` are store branches (`Термоноски`, `Палатки`…) plus
     * "Туристическое снаряжение бу" (94, б/у-on-sale) and "Ремонт
     * снаряжения" (58, a service, not a catalogue at all) — ADR 0017. The
     * root list is explicit, not derived by "keep branches that have
     * products": four of the eight roots have zero rental products of their
     * own (kayaks, snowboards, power banks) and are still real branches.
     */
    public function categories(): Collection;

    /**
     * uk_UA category names keyed by legacy shop_category.id — for **all**
     * 118 `shop_category` rows, store branches included, not scoped to
     * `categories()`'s 75. Callers filter against `categories()` themselves
     * (E-03: `CatalogueImporter` does so implicitly, by only ever looking
     * up ids it already iterates from `categories()`; `CatalogueReconciler`
     * does so explicitly).
     *
     * @return array<int, string>
     */
    public function categoryUkNames(): array;

    /**
     * uk_UA category texts (P-112) keyed by subtype (description,
     * meta_title, meta_description) then legacy shop_category.id; blank
     * values absent. Covers all 118 categories, like `categoryUkNames()`.
     * The ru side of the same texts is on `categories()` rows
     * (`description`, `meta_title`, `meta_description`).
     *
     * @return array<string, array<int, string>>
     */
    public function categoryUkTexts(): array;

    /**
     * Rows: prokat_id, product_id, enabled, prokat_name, prokat_description,
     * prokat_extra_info, deposit_price, minimum_rental_days_override,
     * weekend_mode, maximum_quantity, buffer_days, price_1..price_14,
     * price_next, category_id, url, product_name, product_description,
     * product_summary, product_status, product_price (shop_product.price,
     * E-02: catalogue_products.price), video_url (P-33,
     * docs/tasks/P-33-product-video.md — `shop_product.video_url`, nullable,
     * filled in 61 of these rows), sku_id (P-34,
     * docs/tasks/P-34-main-variant.md — `shop_product.sku_id`, the legacy
     * `shop_product_skus.id` of the product's main variant, nullable, filled
     * in 200 of these rows), meta_title and meta_description (P-96 —
     * `shop_product.meta_*`, ru SEO text, empty string where unwritten), main_sku_exists (bool — whether that
     * `shop_product_skus` row actually exists; **4** of the 200 filled
     * `sku_id`s point at one that does not, a dangling reference the
     * importer must leave `main_variant_id` `NULL` for rather than invent a
     * variant).
     */
    public function products(): Collection;

    /**
     * uk_UA product text keyed by subtype then legacy shop_product.id.
     * Subtypes: name, prokat_name, description, prokat_description,
     * summary, prokat_extra_info, meta_title, meta_description (P-96).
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

    /**
     * All `shop_category_products` rows for the rental products — the full
     * many-to-many set before any filtering (E-03:
     * docs/tasks/E-03-rental-catalogue-scope.md). **302 rows** (measured
     * 2026-09-24), including the 9 that point into store categories
     * (cross-sell, ADR 0017) — this method does not drop them; the caller
     * filters against `categories()`'s scope, because "which links survive"
     * is a transformation rule the caller/reconciler owns, not something to
     * bake into the legacy read.
     *
     * Rows: product_id, category_id, sort.
     *
     * @return Collection<int, object{product_id: int, category_id: int, sort: int}>
     */
    public function productCategoryLinks(): Collection;
}
