<?php

namespace App\Modules\Rental\Etl;

use Illuminate\Support\Facades\DB;

/**
 * P-311: `remont-turisticheskogo-snaryazheniya` is published in legacy (shop_category 58,
 * status 1, no products) and indexed, but the importer takes the rental subset by products and
 * by the branch roots it lists, so the page was a 404 in both languages.
 *
 * **Why a row with `legacy_id` NULL.** `CatalogueImporter::pruneStoreCategories()` deletes every
 * row whose `legacy_id` is set and not among the rental branches - a row carrying 58 would be
 * removed by the next import. A row without `legacy_id` is outside the import (its updates, its
 * pruning) and outside the reconciliation, which counts only owned rows
 * (`CatalogueReconciler::checkCategories()`). The importer's scope is not widened.
 *
 * **Why a command and not a migration.** A migration puts the row into every test database too,
 * and fifteen tests that count categories and translations went red on it. The row is data of
 * the production site, like the imports, so it is made by `rental:catalogue:repair-category:seed`
 * (a step of the restore recipe in CLAUDE.md).
 *
 * **The text** is legacy's, byte for byte, in `database/data/repair-category.json` (JSON keeps
 * the carriage returns that git would normalise in a source file, and keeps table markup out of
 * `app/`, where a guard forbids it). ru from `shop_category`, uk from `mylang`, measured
 * 2026-10-17: description 1 669 / 1 645 bytes, uk name 35, meta_title 87, meta_description 238.
 * A blank ru `meta_title` is NULL, as the importer writes blanks.
 *
 * **The picture (P-462).** The legacy twin of this row is `shop_category` 58 (same url, parent_id 0,
 * status 1), and it has a `shop_wmimageincat_images` row (57). P-311 kept the row out of the ETL on
 * purpose, and that reason still stands (prune, the COUNT and "left store categories" checks, the
 * text the owner decides on - `KnownSnapshotDivergences`), so the row stays `legacy_id` NULL and
 * does NOT become owned. Instead the category-image import is told about this one pair:
 * `LEGACY_ID` lets `LegacyCategoryImageRepository` include image rows of legacy 58, and
 * `localId()` lets `CategoryImageImporter` / `CategoryImageReconciler` resolve it by slug.
 * Nothing else about the category is imported.
 */
final class RepairServiceCategory
{
    public const SLUG = 'remont-turisticheskogo-snaryazheniya';

    /** `shop_category.id` of the legacy twin (measured 2026-10-25). Used for its picture only. */
    public const LEGACY_ID = 58;

    public static function exists(): bool
    {
        return DB::table('catalogue_categories')->whereRaw('BINARY slug = ?', [self::SLUG])->exists();
    }

    /**
     * Our id of the hand-made row, or null when it is absent or has become owned (`legacy_id` set -
     * then the ordinary legacy_id map already resolves it).
     */
    public static function localId(): ?int
    {
        $id = DB::table('catalogue_categories')->whereRaw('BINARY slug = ?', [self::SLUG])->whereNull('legacy_id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @return array<string, array<string, ?string>> locale => name, description, seo_title, seo_description
     */
    public static function translations(): array
    {
        return json_decode((string) file_get_contents(database_path('data/repair-category.json')), true, 8, JSON_THROW_ON_ERROR);
    }

    /**
     * Writes the category and its two translations when no category has the slug yet; a row that
     * is there is never touched.
     */
    public static function create(): bool
    {
        if (self::exists()) {
            return false;
        }

        $translations = self::translations();

        DB::transaction(function () use ($translations) {
            $now = now();
            $id = DB::table('catalogue_categories')->insertGetId([
                'parent_id' => null,
                'legacy_id' => null,
                'slug' => self::SLUG,
                'is_active' => true,
                'includes_subcategory_products' => false,
                'show_on_homepage' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($translations as $locale => $fields) {
                DB::table('catalogue_category_translations')->insert([
                    'catalogue_category_id' => $id,
                    'locale' => $locale,
                    ...$fields,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });

        return true;
    }
}
