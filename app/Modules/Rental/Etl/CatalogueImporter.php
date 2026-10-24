<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use App\Modules\Rental\Models\CatalogueProduct;
use App\Modules\Rental\Models\CatalogueProductTranslation;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Models\RentalTariffTier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `rental:catalogue:import` — docs/tasks/E-01-rental-catalogue-etl.md,
 * narrowed and extended with categories in E-03,
 * docs/tasks/E-03-rental-catalogue-scope.md.
 *
 * Idempotent: every write is an `updateOrCreate` keyed by `legacy_id` (or,
 * for translations, by the `(entity_id, locale)` unique key the schema
 * already enforces — docs/architecture/rental-schema.md notes translation
 * tables don't need their own `legacy_id` for exactly this reason). Tariff
 * tiers are the one exception: they carry no `legacy_id` at all (sparse,
 * no stable per-row legacy identity), so each run deletes and rewrites the
 * full tier set for a tariff — same end state every time, which is all the
 * idempotency requirement asks for. The `catalogue_category_product` pivot is
 * idempotent the same way: `sync()` per product leaves the exact same rows
 * (id, sort included) on every run, given the same legacy data.
 *
 * E-03 scope: `LegacyCatalogueSource::categories()` returns only the 75
 * rental branches (the 43 store branches are never created here in the
 * first place), and `pruneStoreCategories()` deletes any leftover row a
 * pre-E-03 run left behind — but only once it has proven nothing still
 * references it.
 *
 * P-15, docs/tasks/P-15-derived-prices.md: this importer no longer writes
 * `article`, `price` or `used_price` — all three are derived from
 * `catalogue_product_variants` on read (`CatalogueProduct::price()` /
 * `usedPrice()` / `article()`), populated by `VariantImporter`
 * (`rental:catalogue:variants:import`), not here. E-04's `LegacyArticlePolicy`
 * and E-02's price-from-SKU rule this importer used to run are gone with
 * the columns they fed.
 *
 * P-46: products that are neither rented nor published are not read from
 * legacy at all (`LegacyRentalScope`), and a product that is not rented gets
 * no tariff (`importTariff()`); an existing one is removed.
 *
 * P-45, docs/tasks/P-45-publication-etl.md: `is_published` now comes from
 * `shop_product.status` on every run, alongside `is_rentable` (P-44). It used
 * to be left untouched; that rule is cancelled.
 */
class CatalogueImporter
{
    public function __construct(private readonly LegacyCatalogueSource $legacy) {}

    public function import(): ImportSummary
    {
        $summary = new ImportSummary;

        DB::transaction(function () use ($summary) {
            $categories = $this->legacy->categories();
            $categoryIdMap = $this->importCategories($summary, $categories);
            $this->importProducts($summary, $categoryIdMap);
            // Runs last, deliberately: pruning reads whatever
            // importProducts() just left behind, so any reference this
            // run itself just cleared (e.g. a canonical repointed away
            // from a store category) is already gone before the check
            // that guards the delete (E-03,
            // docs/tasks/E-03-rental-catalogue-scope.md, "Готово, коли").
            $this->pruneStoreCategories($summary, $categories);
        });

        return $summary;
    }

    /**
     * @param  Collection<int, object>  $categories  the rental branches only
     *                                               — LegacyCatalogueSource::categories()
     * @return array<int, int> legacy shop_category.id => catalogue_categories.id
     */
    private function importCategories(ImportSummary $summary, Collection $categories): array
    {
        $ukNames = $this->legacy->categoryUkNames();
        $ukTexts = $this->legacy->categoryUkTexts();

        $idMap = [];

        // Pass 1: create/update every category without touching parent_id —
        // a child can legally appear before its parent in `shop_category.id`
        // order, and parent_id must reference an *already known* new id.
        foreach ($categories as $row) {
            // P-32, docs/tasks/P-32-category-urls.md: `slug` is the address
            // segment, `shop_category.url` unchanged — written unconditionally
            // on every run, the same idiom as `catalogue_products.slug` below
            // (importProducts()), not a value the importer ever preserves
            // across a run once legacy disagrees with it.
            $category = CatalogueCategory::updateOrCreate(
                ['legacy_id' => $row->id],
                [
                    'is_active' => (bool) $row->status,
                    'slug' => $row->url,
                    // P-332: the nested-set position, the order the storefront lists categories in.
                    // A source that does not carry it (a test double) leaves it empty.
                    'tree_order' => isset($row->left_key) ? (int) $row->left_key : null,
                    // P-407: `shop_category.sort_price_table`, the order of the blocks in the price table.
                    'price_table_order' => isset($row->sort_price_table) ? (int) $row->sort_price_table : null,
                ],
            );

            $idMap[(int) $row->id] = $category->id;
            $summary->categoriesImported++;
        }

        // Pass 2: wire up parent_id now that every legacy id is mapped.
        // `parent_id = 0` is the legacy root sentinel here (distinct from
        // the "inherit" sentinels on catalogue_products/rental_tariffs).
        foreach ($categories as $row) {
            $legacyParentId = (int) $row->parent_id;
            $parentId = $legacyParentId !== 0 ? ($idMap[$legacyParentId] ?? null) : null;

            CatalogueCategory::where('id', $idMap[(int) $row->id])->update(['parent_id' => $parentId]);
        }

        // Translations: ru from the base column (always present, measured
        // 2026-09-23), uk from mylang only when present (ADR 0009 — a
        // missing translation is not created, never backfilled with ru text).
        foreach ($categories as $row) {
            $categoryId = $idMap[(int) $row->id];

            CatalogueCategoryTranslation::updateOrCreate(
                ['catalogue_category_id' => $categoryId, 'locale' => 'ru'],
                [
                    'name' => $row->name,
                    // P-112: description and SEO, 1:1 (HTML untouched), blank
                    // -> NULL. `summary` is deliberately never written: legacy
                    // has one category text, no announcement.
                    'description' => $this->filled($row->description) ? $row->description : null,
                    'seo_title' => $this->filled($row->meta_title) ? $row->meta_title : null,
                    'seo_description' => $this->filled($row->meta_description) ? $row->meta_description : null,
                ],
            );
            $summary->categoryTranslationsRu++;

            $ukName = $ukNames[(int) $row->id] ?? null;
            if ($ukName !== null) {
                CatalogueCategoryTranslation::updateOrCreate(
                    ['catalogue_category_id' => $categoryId, 'locale' => 'uk'],
                    [
                        'name' => $ukName,
                        'description' => $ukTexts['description'][(int) $row->id] ?? null,
                        'seo_title' => $ukTexts['meta_title'][(int) $row->id] ?? null,
                        'seo_description' => $ukTexts['meta_description'][(int) $row->id] ?? null,
                    ],
                );
                $summary->categoryTranslationsUk++;
            }
        }

        return $idMap;
    }

    /**
     * @param  array<int, int>  $categoryIdMap
     */
    private function importProducts(ImportSummary $summary, array $categoryIdMap): void
    {
        $products = $this->legacy->products();
        $ukTexts = $this->legacy->productUkTexts();

        // Grouped by legacy product id: E-03,
        // docs/tasks/E-03-rental-catalogue-scope.md, "Звʼязки". 302 rows
        // total (measured 2026-09-24); filtering against $categoryIdMap
        // below is what drops the 9 that point into store categories —
        // there is no separate exclusion list, the category scope itself
        // is the filter.
        $categoryLinks = [];
        foreach ($this->legacy->productCategoryLinks() as $link) {
            $categoryLinks[(int) $link->product_id][] = $link;
        }

        foreach ($products as $row) {
            // Three rental products have no legacy category (measured
            // 2026-09-23); catalogue_category_id is nullable for exactly this
            // (docs/architecture/rental-schema.md).
            $legacyCategoryId = $row->category_id !== null ? (int) $row->category_id : null;
            $rentalCategoryId = $legacyCategoryId !== null ? ($categoryIdMap[$legacyCategoryId] ?? null) : null;

            $ruName = $this->filled($row->prokat_name) ? $row->prokat_name : $row->product_name;
            $ruDescription = $this->filled($row->prokat_description) ? $row->prokat_description : $row->product_description;

            $product = CatalogueProduct::updateOrCreate(
                ['legacy_id' => (int) $row->product_id],
                [
                    // The canonical category is deliberately cleared here and
                    // set further down, after the pivot link exists: ADR 0016
                    // requires the canonical to be among categories(), and the
                    // model enforces that on every save. The whole import runs
                    // inside one transaction, so nothing outside sees the gap.
                    'catalogue_category_id' => null,
                    // P-310: the dump is older than production's rename of two slugs.
                    'slug' => RenamedProductSlugs::slugFor((int) $row->product_id, (string) $row->url),
                    // P-33, docs/tasks/P-33-product-video.md: same idiom as
                    // `slug` above — legacy has a source for this column
                    // (`shop_product.video_url`), so it is overwritten
                    // unconditionally every run, null included, never
                    // conditionally preserved. `filled()` — the same helper
                    // `ruName`/`ruDescription` use above — turns the one
                    // legacy row with `video_url = ''` (measured 2026-09-27)
                    // into null rather than a stored empty string, matching
                    // "заповнений у 61 товарі": that row does not count as
                    // one of the 61 and must not read as filled here either.
                    'video_url' => $this->filled($row->video_url) ? $row->video_url : null,
                    // P-44, ADR 0024: the rental axis, 1:1 from the one
                    // legacy boolean that exists for it, shop_prokat.enabled.
                    // Written explicitly on every run: the column default
                    // (true) is for new hand-made rows, never for an import.
                    'is_rentable' => (bool) $row->enabled,
                    // P-45, ADR 0024: the publication axis, 1:1 from
                    // `shop_product.status`, written on every run with the
                    // fields beside it (no separate pass). The column default
                    // (false) is for new hand-made rows, never for an import:
                    // an existing product carries its legacy value.
                    'is_published' => $this->published($row),
                    // Legacy shopProkatProductPolicy applies the override
                    // only when it is > 0, so 0 means "no override".
                    'min_rental_days' => $row->minimum_rental_days_override > 0
                        ? (int) $row->minimum_rental_days_override
                        : null,
                    'servicing_days' => (int) $row->buffer_days,
                    'deposit_amount' => $row->deposit_price > 0 ? $row->deposit_price : null,
                ],
            );

            // Full category set first, canonical second — ADR 0016's
            // invariant requires the canonical to already be a real link
            // when CatalogueProduct::saving() checks it, and `sync()` below is
            // the one place that link is created, so it must run before the
            // `save()` that assigns the canonical (docs/architecture/rental-schema.md,
            // "Інваріант канонічної категорії"). `sync()`, not
            // `syncWithoutDetaching()`, on purpose: it also clears any pivot
            // row a previous run (or the pre-E-03 state) left pointing at a
            // category no longer in this product's legacy links, which is
            // what makes re-running the import idempotent after the legacy
            // data — or this importer's own rules — change.
            $syncData = [];
            foreach ($categoryLinks[(int) $row->product_id] ?? [] as $link) {
                $mappedCategoryId = $categoryIdMap[(int) $link->category_id] ?? null;
                if ($mappedCategoryId !== null) {
                    $syncData[$mappedCategoryId] = ['sort' => (int) $link->sort];
                }
            }
            if ($rentalCategoryId !== null) {
                // The canonical is always a real link even on the one
                // measured case (legacy product 357) where legacy's own
                // shop_category_products has no row for it: ADR 0016 requires
                // it to be among categories(), and "не вигадувати" (E-03)
                // forbids inventing a *substitute* category, not forgoing the
                // pivot row a valid canonical needs to exist. Sort defaults
                // to 0, same as the column default, since legacy has no
                // sort value for a link it never recorded.
                $syncData[$rentalCategoryId] ??= ['sort' => 0];
            }

            $product->categories()->sync($syncData);
            $summary->categoryLinksImported += count($syncData);

            if ($rentalCategoryId !== null) {
                $product->fill(['catalogue_category_id' => $rentalCategoryId])->save();
            }

            $summary->productsImported++;

            CatalogueProductTranslation::updateOrCreate(
                ['catalogue_product_id' => $product->id, 'locale' => 'ru'],
                [
                    'name' => $ruName,
                    // P-448: the plain name of the item, apart from the rental name of the page above.
                    'item_name' => $this->filled($row->product_name) ? trim($row->product_name) : null,
                    'summary' => $row->product_summary,
                    'description' => $ruDescription,
                    // P-96: hand-written SEO, 1:1, blank -> NULL (never
                    // generated, never borrowed from the uk side).
                    'seo_title' => $this->filled($row->meta_title) ? $row->meta_title : null,
                    'seo_description' => $this->filled($row->meta_description) ? $row->meta_description : null,
                ],
            )->forceFill(['extra_info' => $row->prokat_extra_info])->save();
            $summary->productTranslationsRu++;

            $ukName = $ukTexts['prokat_name'][(int) $row->product_id]
                ?? $ukTexts['name'][(int) $row->product_id]
                ?? null;

            if ($ukName !== null) {
                $ukDescription = $ukTexts['prokat_description'][(int) $row->product_id]
                    ?? $ukTexts['description'][(int) $row->product_id]
                    ?? null;

                $translation = CatalogueProductTranslation::updateOrCreate(
                    ['catalogue_product_id' => $product->id, 'locale' => 'uk'],
                    [
                        'name' => $ukName,
                        // P-448: `mylang` `name` is the plain name of the item (`prokat_name`, above, is the page's).
                        // None in uk -> NULL, never the ru text (ADR 0009).
                        'item_name' => isset($ukTexts['name'][(int) $row->product_id]) ? trim($ukTexts['name'][(int) $row->product_id]) : null,
                        'summary' => $ukTexts['summary'][(int) $row->product_id] ?? null,
                        'description' => $ukDescription,
                        // P-96: uk SEO stands on its own. It exists whether
                        // or not the ru side has one (measured 2026-10-03:
                        // 2 titles and 3 descriptions have no ru twin); the
                        // ru column is left NULL, never filled with uk text.
                        'seo_title' => $ukTexts['meta_title'][(int) $row->product_id] ?? null,
                        'seo_description' => $ukTexts['meta_description'][(int) $row->product_id] ?? null,
                    ],
                );
                $translation->forceFill([
                    'extra_info' => $ukTexts['prokat_extra_info'][(int) $row->product_id] ?? null,
                ])->save();
                $summary->productTranslationsUk++;
            }

            $this->importTariff($summary, $product->id, $row);
        }
    }

    /**
     * P-46, ADR 0024 ("товар без тарифу існує"): a product that is not let
     * out for rent (`shop_prokat.enabled = 0`) gets no tariff, and one left
     * by an earlier run is deleted — a stale empty tariff would claim a
     * rental price list that does not exist. No placeholder tariff is ever
     * invented. The tiers go with the tariff (ON DELETE CASCADE, asserted in
     * SchemaTest); they are deleted explicitly first all the same.
     */
    private function importTariff(ImportSummary $summary, int $productId, object $row): void
    {
        if (! (bool) $row->enabled) {
            $stale = RentalTariff::where('catalogue_product_id', $productId)
                ->orWhere('legacy_id', (int) $row->prokat_id)
                ->get();
            foreach ($stale as $tariff) {
                RentalTariffTier::where('tariff_id', $tariff->id)->delete();
                $tariff->delete();
                $summary->tariffsRemoved++;
            }

            return;
        }

        $tariff = RentalTariff::updateOrCreate(
            ['legacy_id' => (int) $row->prokat_id],
            [
                'catalogue_product_id' => $productId,
                // shop_prokat prices are always in the shop's main currency
                // (docs/migration/06-pricing-model.md, Q7) — never converted.
                'currency' => 'UAH',
                'price_next' => $row->price_next,
                'tier_count' => 14,
                'weekend_mode' => match ((int) $row->weekend_mode) {
                    1 => 'enabled',
                    0 => 'disabled',
                    default => null, // -1 = "inherit" (ADR 0014, deviation 2)
                },
            ],
        );
        $summary->tariffsImported++;

        // Sparse rewrite: no legacy_id per tier, so the simplest idempotent
        // strategy is delete-then-insert rather than diffing (docblock above).
        RentalTariffTier::where('tariff_id', $tariff->id)->delete();

        for ($day = 1; $day <= 14; $day++) {
            $price = $row->{"price_{$day}"};
            if ($price > 0) {
                RentalTariffTier::create([
                    'tariff_id' => $tariff->id,
                    'day' => $day,
                    'price' => $price,
                ]);
                $summary->tariffTiersImported++;
            }
        }
    }

    /**
     * The 43 store branches (docs/tasks/E-03-rental-catalogue-scope.md,
     * "Прокатні гілки") are never created by `importCategories()` in the
     * first place — `$categories` already excludes them — but a
     * `catalogue_categories` row for one can still exist from an earlier run
     * (E-01 imported all 118). This deletes exactly those leftover rows,
     * and only after proving nothing still points at them: any
     * `catalogue_products.catalogue_category_id` or `catalogue_category_product` row
     * referencing one aborts the whole import instead of deleting anything
     * ("Готово, коли": "якщо посилається — зупиняється й звітує, а не
     * видаляє"). Runs after `importProducts()` on purpose: that is what
     * clears a stale canonical or pivot row still pointing at a store
     * category from a pre-E-03 import.
     *
     * @param  Collection<int, object>  $categories  the 75 rental branches
     */
    private function pruneStoreCategories(ImportSummary $summary, Collection $categories): void
    {
        $keepLegacyIds = $categories->pluck('id')->map(fn ($id) => (int) $id)->all();

        $obsolete = CatalogueCategory::whereNotNull('legacy_id')
            ->whereNotIn('legacy_id', $keepLegacyIds)
            ->get();

        if ($obsolete->isEmpty()) {
            return;
        }

        $blocked = [];
        foreach ($obsolete as $category) {
            $productRefs = CatalogueProduct::where('catalogue_category_id', $category->id)->count();
            $pivotRefs = DB::table('catalogue_category_product')->where('catalogue_category_id', $category->id)->count();

            if ($productRefs > 0 || $pivotRefs > 0) {
                $blocked[] = sprintf(
                    'legacy_id=%d: %d product(s), %d pivot row(s)',
                    $category->legacy_id,
                    $productRefs,
                    $pivotRefs,
                );
            }
        }

        if ($blocked !== []) {
            throw new RuntimeException(
                'Refusing to delete store categories still referenced: '.implode('; ', $blocked)
            );
        }

        foreach ($obsolete as $category) {
            $category->delete();
            $summary->categoriesRemoved++;
        }
    }

    /**
     * `shop_product.status` is `tinyint(1)`; measured 2026-10-01 on the 201
     * rental products it holds only 0 (50) and 1 (151). A boolean column
     * would silently collapse any third value, so anything else stops the
     * import (P-45: what a third value means is the owner's call).
     */
    private function published(object $row): bool
    {
        return match ((int) $row->product_status) {
            1 => true,
            0 => false,
            default => throw new RuntimeException(sprintf(
                'shop_product.status=%s on legacy product %d is neither 0 nor 1; refusing to collapse it into a boolean (P-45).',
                var_export($row->product_status, true),
                (int) $row->product_id,
            )),
        };
    }

    private function filled(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
