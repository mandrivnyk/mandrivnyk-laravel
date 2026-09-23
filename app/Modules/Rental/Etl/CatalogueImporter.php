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

        foreach ($products as $row) {
            $legacyCategoryId = $row->category_id !== null ? (int) $row->category_id : null;
            $rentalCategoryId = $legacyCategoryId !== null ? ($categoryIdMap[$legacyCategoryId] ?? null) : null;

            if ($rentalCategoryId === null) {
                // No documented legacy category on this product (3 rows,
                // measured 2026-09-23) — rental_products.rental_category_id
                // has no nullable escape hatch (docs/architecture/rental-schema.md
                // does not mark it nullable), and inventing a category is
                // exactly the kind of decision CLAUDE.md reserves for the
                // owner. Skip and report, don't guess.
                $summary->productsSkipped[(int) $row->product_id] = 'missing shop_product.category_id';

                continue;
            }

            $ruName = $this->filled($row->prokat_name) ? $row->prokat_name : $row->product_name;
            $ruDescription = $this->filled($row->prokat_description) ? $row->prokat_description : $row->product_description;

            $product = RentalProduct::updateOrCreate(
                ['legacy_id' => (int) $row->product_id],
                [
                    'rental_category_id' => $rentalCategoryId,
                    'slug' => $row->url,
                    // No legacy field maps to a per-product article/SKU code
                    // 1:1 (179 of 201 rental products have multiple
                    // shop_product_skus rows, measured 2026-09-23) — left
                    // empty rather than invented. See the E-01 report,
                    // "Відкриті питання".
                    'article' => '',
                    // rental_products.status has no enum and the schema
                    // document does not enumerate its values (see that
                    // migration's docblock); mapped 1:1 from the one legacy
                    // boolean that exists for it, shop_prokat.enabled.
                    'status' => $row->enabled ? 'enabled' : 'disabled',
                    'condition' => 'new',
                    'min_rental_days' => $row->minimum_rental_days_override > 0
                        ? (int) $row->minimum_rental_days_override
                        : null,
                    'max_quantity' => (int) $row->maximum_quantity,
                    'servicing_days' => (int) $row->buffer_days,
                    'deposit_amount' => $row->deposit_price > 0 ? $row->deposit_price : null,
                    'store_product_id' => null,
                ],
            );
            $summary->productsImported++;

            $ruSummary = $this->fitSummary($row->product_summary, (int) $row->product_id, 'ru', $summary);

            RentalProductTranslation::updateOrCreate(
                ['rental_product_id' => $product->id, 'locale' => 'ru'],
                [
                    'name' => $ruName,
                    'summary' => $ruSummary,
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
                $ukSummary = $this->fitSummary(
                    $ukTexts['summary'][(int) $row->product_id] ?? null,
                    (int) $row->product_id,
                    'uk',
                    $summary,
                );

                $translation = RentalProductTranslation::updateOrCreate(
                    ['rental_product_id' => $product->id, 'locale' => 'uk'],
                    [
                        'name' => $ukName,
                        'summary' => $ukSummary,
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
     * `rental_product_translations.summary` is varchar(255); legacy
     * `summary` text can run longer (docs — see ImportSummary::$summaryTooLong).
     * Rather than truncate silently, values that don't fit are dropped
     * (left null) and recorded for the report.
     */
    private function fitSummary(?string $value, int $legacyProductId, string $locale, ImportSummary $summary): ?string
    {
        if ($value === null || mb_strlen($value) <= 255) {
            return $value;
        }

        $summary->summaryTooLong[] = "{$legacyProductId}:{$locale}";

        return null;
    }
}
