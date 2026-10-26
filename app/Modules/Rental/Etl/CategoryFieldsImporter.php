<?php

namespace App\Modules\Rental\Etl;

use App\Modules\Rental\Models\CatalogueAttribute;
use App\Modules\Rental\Models\CatalogueCategory;
use App\Modules\Rental\Models\CatalogueCategoryTranslation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `rental:catalogue:category-fields:import` — P-90,
 * docs/tasks/P-90-category-fields.md.
 *
 * Carries what a category has in legacy and had no place for in the schema:
 * `meta_keywords` (ru from the base column, uk from `mylang`), the listing
 * switch `include_sub_categories`, "on the homepage" and the ordered list of
 * filters. Runs after `rental:catalogue:import` (categories, by `legacy_id`)
 * and `rental:catalogue:features:import` (a filter points at a characteristic,
 * by `legacy_id`). It touches nothing but those columns and the filter pivot.
 *
 * Idempotent: every column is written from legacy on every run, and the
 * filter set of a category is synced (same rows, same `sort`).
 *
 * ADR 0009 / E-06: a keyword with no Ukrainian original creates no uk row; and
 * the uk row is never *created* here — it is the name that makes it exist
 * (`name` is NOT NULL), so keywords only fill an existing translation, and a
 * missing one is named on the summary, not invented.
 *
 * "On the homepage" comes from the category parameter `show_on_homepage`, the
 * one the legacy theme reads; `shop_category.show_main_page` is not carried
 * (see the migration docblock and the P-90 report).
 */
class CategoryFieldsImporter
{
    public function __construct(private readonly LegacyCategoryFieldsSource $legacy) {}

    public function import(): CategoryFieldsImportSummary
    {
        $summary = new CategoryFieldsImportSummary;

        $rows = $this->legacy->categories();
        $ukKeywords = $this->legacy->ukKeywords();
        $categoryIds = CatalogueCategory::whereNotNull('legacy_id')->pluck('id', 'legacy_id');
        $attributeIds = CatalogueAttribute::whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        DB::transaction(function () use ($rows, $ukKeywords, $categoryIds, $attributeIds, $summary) {
            foreach ($rows as $row) {
                $legacyId = (int) $row->id;
                $categoryId = $categoryIds[$legacyId] ?? null;
                if ($categoryId === null) {
                    $summary->skippedNoCategory[] = $legacyId;

                    continue;
                }

                $includes = $this->includesSubcategories($row);
                $homepage = self::homepage($row->show_on_homepage_param);

                CatalogueCategory::where('id', $categoryId)->update([
                    'includes_subcategory_products' => $includes,
                    'show_on_homepage' => $homepage,
                ]);
                $summary->categoriesUpdated++;
                $includes && $summary->includesSubcategoryProducts++;
                $homepage && $summary->showOnHomepage++;

                $this->keywords($summary, $legacyId, (int) $categoryId, 'ru', $this->filled($row->meta_keywords) ? $row->meta_keywords : null);
                $this->keywords($summary, $legacyId, (int) $categoryId, 'uk', $ukKeywords[$legacyId] ?? null);

                $this->filters($summary, $legacyId, (int) $categoryId, (string) $row->filter, $attributeIds);
            }
        });

        return $summary;
    }

    /**
     * The one rule shared with the reconciler's reading of legacy: the theme
     * treats `1` and `true` as on, anything else (`0`, `false`, absent) as off.
     */
    public static function homepage(?string $param): bool
    {
        return in_array(trim((string) $param), ['1', 'true'], true);
    }

    /**
     * @return list<string> the tokens of a legacy `filter` string, in order
     */
    public static function filterTokens(?string $filter): array
    {
        if ($filter === null || trim($filter) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $filter)), fn ($t) => $t !== ''));
    }

    private function includesSubcategories(object $row): bool
    {
        return match ((int) $row->include_sub_categories) {
            1 => true,
            0 => false,
            default => throw new RuntimeException(sprintf(
                'shop_category.include_sub_categories=%s on legacy category %d is neither 0 nor 1 (P-90).',
                var_export($row->include_sub_categories, true),
                (int) $row->id,
            )),
        };
    }

    private function keywords(CategoryFieldsImportSummary $summary, int $legacyId, int $categoryId, string $locale, ?string $value): void
    {
        $translation = CatalogueCategoryTranslation::where('catalogue_category_id', $categoryId)->where('locale', $locale)->first();

        if ($translation === null) {
            if ($value !== null) {
                $summary->skippedNoTranslation[] = "{$legacyId}:{$locale}";
            }

            return;
        }

        $translation->update(['seo_keywords' => $value]);

        if ($value !== null) {
            $locale === 'ru' ? $summary->keywordsRu++ : $summary->keywordsUk++;
        }
    }

    /**
     * @param  Collection<int|string, int>  $attributeIds  characteristic legacy_id => id
     */
    private function filters(CategoryFieldsImportSummary $summary, int $legacyId, int $categoryId, string $filter, $attributeIds): void
    {
        $order = [];

        foreach (self::filterTokens($filter) as $token) {
            $attributeId = ctype_digit($token) ? ($attributeIds[(int) $token] ?? null) : null;
            if ($attributeId === null) {
                $summary->unresolvedFilterTokens[] = "{$legacyId}:{$token}";

                continue;
            }
            $order[(int) $token] = $attributeId;
        }

        // P-460 (owner, 25.10): one named swap of two groups, applied AFTER the legacy's own order - otherwise the
        // next import would undo what the owner asked for. The list is {@see KnownFilterOrder}, and the
        // reconciler reads the same one, so the check stays honest.
        $sync = [];
        $position = 0;
        foreach (KnownFilterOrder::applied($legacyId, array_keys($order)) as $token) {
            $sync[$order[$token]] = ['sort' => $position++];
        }

        $changes = CatalogueCategory::findOrFail($categoryId)->filters()->sync($sync);
        $summary->filterLinks += count($sync);
        $summary->filterLinksPruned += count($changes['detached']);
        $sync !== [] && $summary->categoriesWithFilters++;
    }

    private function filled(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
