<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Models\RentalCategory;
use App\Modules\Rental\Models\RentalCategoryTranslation;
use App\Modules\Rental\Models\RentalProduct;
use App\Modules\Rental\Models\RentalProductTranslation;
use App\Modules\Rental\Models\RentalTariff;
use App\Modules\Rental\Models\RentalTariffTier;
use Illuminate\Support\Facades\DB;

/**
 * `rental:catalogue:import` — docs/tasks/E-01-rental-catalogue-etl.md.
 *
 * Idempotent: every write is an `updateOrCreate` keyed by `legacy_id` (or,
 * for translations, by the `(entity_id, locale)` unique key the schema
 * already enforces — docs/architecture/rental-schema.md notes translation
 * tables don't need their own `legacy_id` for exactly this reason). Tariff
 * tiers are the one exception: they carry no `legacy_id` at all (sparse,
 * no stable per-row legacy identity), so each run deletes and rewrites the
 * full tier set for a tariff — same end state every time, which is all the
 * idempotency requirement asks for.
 */
class CatalogueImporter
{
    public function __construct(private readonly LegacyCatalogueSource $legacy) {}

    public function import(): ImportSummary
    {
        $summary = new ImportSummary;

        DB::transaction(function () use ($summary) {
            $categoryIdMap = $this->importCategories($summary);
            $this->importProducts($summary, $categoryIdMap);
        });

        return $summary;
    }

    /**
     * @return array<int, int> legacy shop_category.id => rental_categories.id
     */
    private function importCategories(ImportSummary $summary): array
    {
        $categories = $this->legacy->categories();
        $ukNames = $this->legacy->categoryUkNames();

        $idMap = [];

        // Pass 1: create/update every category without touching parent_id —
        // a child can legally appear before its parent in `shop_category.id`
        // order, and parent_id must reference an *already known* new id.
        foreach ($categories as $row) {
            $category = RentalCategory::updateOrCreate(
                ['legacy_id' => $row->id],
                ['is_active' => (bool) $row->status],
            );

            $idMap[(int) $row->id] = $category->id;
            $summary->categoriesImported++;
        }

        // Pass 2: wire up parent_id now that every legacy id is mapped.
        // `parent_id = 0` is the legacy root sentinel here (distinct from
        // the "inherit" sentinels on rental_products/rental_tariffs).
        foreach ($categories as $row) {
            $legacyParentId = (int) $row->parent_id;
            $parentId = $legacyParentId !== 0 ? ($idMap[$legacyParentId] ?? null) : null;

            RentalCategory::where('id', $idMap[(int) $row->id])->update(['parent_id' => $parentId]);
        }

        // Translations: ru from the base column (always present, measured
        // 2026-09-23), uk from mylang only when present (ADR 0009 — a
        // missing translation is not created, never backfilled with ru text).
        foreach ($categories as $row) {
            $categoryId = $idMap[(int) $row->id];

            RentalCategoryTranslation::updateOrCreate(
                ['rental_category_id' => $categoryId, 'locale' => 'ru'],
                ['name' => $row->name],
            );
            $summary->categoryTranslationsRu++;

            $ukName = $ukNames[(int) $row->id] ?? null;
            if ($ukName !== null) {
                RentalCategoryTranslation::updateOrCreate(
                    ['rental_category_id' => $categoryId, 'locale' => 'uk'],
                    ['name' => $ukName],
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
        $skuCodes = $this->legacy->productSkuCodes();
        $usedPriceSkus = $this->legacy->productUsedPriceSkus();

        foreach ($products as $row) {
            // Three rental products have no legacy category (measured
            // 2026-09-23); rental_category_id is nullable for exactly this
            // (docs/architecture/rental-schema.md).
            $legacyCategoryId = $row->category_id !== null ? (int) $row->category_id : null;
            $rentalCategoryId = $legacyCategoryId !== null ? ($categoryIdMap[$legacyCategoryId] ?? null) : null;

            $ruName = $this->filled($row->prokat_name) ? $row->prokat_name : $row->product_name;
            $ruDescription = $this->filled($row->prokat_description) ? $row->prokat_description : $row->product_description;

            $product = RentalProduct::updateOrCreate(
                ['legacy_id' => (int) $row->product_id],
                [
                    // The canonical category is deliberately cleared here and
                    // set further down, after the pivot link exists: ADR 0016
                    // requires the canonical to be among categories(), and the
                    // model enforces that on every save. The whole import runs
                    // inside one transaction, so nothing outside sees the gap.
                    'rental_category_id' => null,
                    'slug' => $row->url,
                    'article' => $this->article($skuCodes[(int) $row->product_id] ?? []),
                    // E-02: rental_products.price <- shop_product.price;
                    // 0 in the legacy NOT NULL column means "unset", same
                    // sentinel-to-null translation as deposit_price below.
                    'price' => $row->product_price > 0 ? $row->product_price : null,
                    // E-02: minimum price among the SKUs whose name marks
                    // them "б/у" (LegacyUsedPricePolicy, 1:1 port of
                    // shopProkatPurchaseOfferPolicy::usedPriceFromSkus()).
                    'used_price' => LegacyUsedPricePolicy::usedPrice($usedPriceSkus[(int) $row->product_id] ?? []),
                    // rental_products.status has no enum and the schema
                    // document does not enumerate its values (see that
                    // migration's docblock); mapped 1:1 from the one legacy
                    // boolean that exists for it, shop_prokat.enabled.
                    'status' => $row->enabled ? 'enabled' : 'disabled',
                    'condition' => 'new',
                    // Legacy shopProkatProductPolicy applies the override
                    // only when it is > 0, so 0 means "no override".
                    'min_rental_days' => $row->minimum_rental_days_override > 0
                        ? (int) $row->minimum_rental_days_override
                        : null,
                    'max_quantity' => (int) $row->maximum_quantity,
                    'servicing_days' => (int) $row->buffer_days,
                    'deposit_amount' => $row->deposit_price > 0 ? $row->deposit_price : null,
                    'store_product_id' => null,
                ],
            );

            // Attach the canonical category as a real link, then make it
            // canonical. E-03 adds the product's remaining categories and
            // carries the legacy sort over; this link is already correct
            // and E-03's sync must keep it rather than recreate it.
            if ($rentalCategoryId !== null) {
                $product->categories()->syncWithoutDetaching([$rentalCategoryId]);
                $product->fill(['rental_category_id' => $rentalCategoryId])->save();
            }

            $summary->productsImported++;

            RentalProductTranslation::updateOrCreate(
                ['rental_product_id' => $product->id, 'locale' => 'ru'],
                [
                    'name' => $ruName,
                    'summary' => $row->product_summary,
                    'description' => $ruDescription,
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

                $translation = RentalProductTranslation::updateOrCreate(
                    ['rental_product_id' => $product->id, 'locale' => 'uk'],
                    [
                        'name' => $ukName,
                        'summary' => $ukTexts['summary'][(int) $row->product_id] ?? null,
                        'description' => $ukDescription,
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

    private function importTariff(ImportSummary $summary, int $productId, object $row): void
    {
        $tariff = RentalTariff::updateOrCreate(
            ['legacy_id' => (int) $row->prokat_id],
            [
                'rental_product_id' => $productId,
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

    private function filled(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }

    /**
     * Shop-Script keeps the article on the SKU. It is taken only when the
     * product has exactly one SKU with a non-blank code; otherwise there is
     * no single value, and picking one would be invention
     * (docs/architecture/rental-schema.md).
     *
     * @param  list<string>  $codes
     */
    private function article(array $codes): ?string
    {
        return count($codes) === 1 && $this->filled($codes[0]) ? $codes[0] : null;
    }
}
