<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-13 (docs/tasks/P-13-catalogue-rename.md), ADR 0021.
 *
 * `rental_products`/`rental_categories` and their satellite tables are the
 * catalogue of the rental site, not "things that get rented" — ADR 0021
 * found that a rental product's used variant is both rented and sold, and
 * four gas canisters are catalogue entries that are never rented at all.
 * Data does not move: every table here is `Schema::rename()`, every column
 * a native `RENAME COLUMN`.
 *
 * `rental_product_id`/`rental_category_id` are renamed to
 * `catalogue_product_id`/`catalogue_category_id` **everywhere they occur**,
 * including on `rental_tariffs`, `fleet_units`, `rental_bookings` and
 * `occupancies` — four tables the task card's table list does not mention,
 * because it only lists *tables* being renamed, not the column. Those four
 * tables stay `rental_*` and stay their own entities (tariffs, fleet,
 * bookings, occupancy); only the column that names their target changes,
 * because the target is now `catalogue_products`, and
 * `rental_bookings.catalogue_product_id` is what that column should read.
 * See the port report for the reasoning and the alternative considered.
 *
 * Indexes and foreign-key constraints carry the old names too
 * (`rental_category_product_category_sort_index`,
 * `rental_category_product_product_category_unique`, and every
 * `*_foreign` key generated from the old column/table names). MariaDB
 * has no `RENAME CONSTRAINT` for foreign keys, so each one is dropped and
 * re-added under its new name; `RENAME INDEX` handles the plain and
 * unique indexes, including the ones a foreign key relies on for its
 * supporting index — confirmed empirically against `mandrivnyk_app_test`
 * before writing this file (see the port report).
 *
 * The two translation tables' `(*_id, locale)` unique keys drop the
 * redundant `catalogue_` from the column half of their name
 * (`catalogue_category_translations_category_id_locale_unique`, not
 * `..._catalogue_category_id_locale_unique`): the straightforward name
 * is 67/65 characters and MariaDB's identifier limit is 64.
 */
return new class extends Migration
{
    /**
     * Old table name => new table name, in the order they are renamed.
     */
    private const TABLES = [
        'rental_categories' => 'catalogue_categories',
        'rental_category_translations' => 'catalogue_category_translations',
        'rental_products' => 'catalogue_products',
        'rental_product_translations' => 'catalogue_product_translations',
        'rental_category_product' => 'catalogue_category_product',
    ];

    /**
     * [table (new name), old column, new column].
     */
    private const COLUMNS = [
        ['catalogue_category_translations', 'rental_category_id', 'catalogue_category_id'],
        ['catalogue_products', 'rental_category_id', 'catalogue_category_id'],
        ['catalogue_product_translations', 'rental_product_id', 'catalogue_product_id'],
        ['catalogue_category_product', 'rental_product_id', 'catalogue_product_id'],
        ['catalogue_category_product', 'rental_category_id', 'catalogue_category_id'],
        ['rental_tariffs', 'rental_product_id', 'catalogue_product_id'],
        ['fleet_units', 'rental_product_id', 'catalogue_product_id'],
        ['rental_bookings', 'rental_product_id', 'catalogue_product_id'],
        ['occupancies', 'rental_product_id', 'catalogue_product_id'],
    ];

    /**
     * [table (new name), old index/unique name, new index/unique name].
     *
     * Covers both plain indexes and unique keys that happen to double as a
     * foreign key's supporting index (e.g. the translation tables' locale
     * uniques). `occupancies_availability_index` does not carry an old
     * name and is not listed — it needs no rename.
     */
    private const INDEXES = [
        ['catalogue_categories', 'rental_categories_parent_id_foreign', 'catalogue_categories_parent_id_foreign'],
        ['catalogue_categories', 'rental_categories_legacy_id_index', 'catalogue_categories_legacy_id_index'],
        ['catalogue_category_translations', 'rental_category_translations_rental_category_id_locale_unique', 'catalogue_category_translations_category_id_locale_unique'],
        ['catalogue_products', 'rental_products_slug_unique', 'catalogue_products_slug_unique'],
        ['catalogue_products', 'rental_products_rental_category_id_foreign', 'catalogue_products_catalogue_category_id_foreign'],
        ['catalogue_products', 'rental_products_store_product_id_index', 'catalogue_products_store_product_id_index'],
        ['catalogue_products', 'rental_products_legacy_id_index', 'catalogue_products_legacy_id_index'],
        ['catalogue_product_translations', 'rental_product_translations_rental_product_id_locale_unique', 'catalogue_product_translations_product_id_locale_unique'],
        ['catalogue_category_product', 'rental_category_product_product_category_unique', 'catalogue_category_product_product_category_unique'],
        ['catalogue_category_product', 'rental_category_product_category_sort_index', 'catalogue_category_product_category_sort_index'],
        ['rental_tariffs', 'rental_tariffs_rental_product_id_foreign', 'rental_tariffs_catalogue_product_id_foreign'],
        ['fleet_units', 'fleet_units_rental_product_id_foreign', 'fleet_units_catalogue_product_id_foreign'],
        ['rental_bookings', 'rental_bookings_rental_product_id_foreign', 'rental_bookings_catalogue_product_id_foreign'],
    ];

    /**
     * [table (new name), old constraint, new constraint, column (new name),
     * references table (new name), onDelete].
     */
    private const FOREIGN_KEYS = [
        ['catalogue_categories', 'rental_categories_parent_id_foreign', 'catalogue_categories_parent_id_foreign', 'parent_id', 'catalogue_categories', 'set null'],
        ['catalogue_category_translations', 'rental_category_translations_rental_category_id_foreign', 'catalogue_category_translations_catalogue_category_id_foreign', 'catalogue_category_id', 'catalogue_categories', 'cascade'],
        ['catalogue_products', 'rental_products_rental_category_id_foreign', 'catalogue_products_catalogue_category_id_foreign', 'catalogue_category_id', 'catalogue_categories', null],
        ['catalogue_product_translations', 'rental_product_translations_rental_product_id_foreign', 'catalogue_product_translations_catalogue_product_id_foreign', 'catalogue_product_id', 'catalogue_products', 'cascade'],
        ['catalogue_category_product', 'rental_category_product_rental_category_id_foreign', 'catalogue_category_product_catalogue_category_id_foreign', 'catalogue_category_id', 'catalogue_categories', 'cascade'],
        ['catalogue_category_product', 'rental_category_product_rental_product_id_foreign', 'catalogue_category_product_catalogue_product_id_foreign', 'catalogue_product_id', 'catalogue_products', 'cascade'],
        ['rental_tariffs', 'rental_tariffs_rental_product_id_foreign', 'rental_tariffs_catalogue_product_id_foreign', 'catalogue_product_id', 'catalogue_products', null],
        ['fleet_units', 'fleet_units_rental_product_id_foreign', 'fleet_units_catalogue_product_id_foreign', 'catalogue_product_id', 'catalogue_products', null],
        ['rental_bookings', 'rental_bookings_rental_product_id_foreign', 'rental_bookings_catalogue_product_id_foreign', 'catalogue_product_id', 'catalogue_products', null],
        ['occupancies', 'occupancies_rental_product_id_foreign', 'occupancies_catalogue_product_id_foreign', 'catalogue_product_id', 'catalogue_products', null],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $old => $new) {
            Schema::rename($old, $new);
        }

        foreach (self::COLUMNS as [$table, $oldColumn, $newColumn]) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->renameColumn($oldColumn, $newColumn));
        }

        foreach (self::INDEXES as [$table, $oldIndex, $newIndex]) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->renameIndex($oldIndex, $newIndex));
        }

        foreach (self::FOREIGN_KEYS as [$table, $oldConstraint, $newConstraint, $column, $references, $onDelete]) {
            Schema::table($table, function (Blueprint $blueprint) use ($oldConstraint, $newConstraint, $column, $references, $onDelete) {
                $blueprint->dropForeign($oldConstraint);
                $foreign = $blueprint->foreign($column, $newConstraint)->references('id')->on($references);
                if ($onDelete !== null) {
                    $foreign->onDelete($onDelete);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::FOREIGN_KEYS) as [$table, $oldConstraint, $newConstraint, $column, $references, $onDelete]) {
            Schema::table($table, function (Blueprint $blueprint) use ($oldConstraint, $newConstraint, $column, $references, $onDelete) {
                $blueprint->dropForeign($newConstraint);
                $foreign = $blueprint->foreign($column, $oldConstraint)->references('id')->on($references);
                if ($onDelete !== null) {
                    $foreign->onDelete($onDelete);
                }
            });
        }

        foreach (array_reverse(self::INDEXES) as [$table, $oldIndex, $newIndex]) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->renameIndex($newIndex, $oldIndex));
        }

        foreach (array_reverse(self::COLUMNS) as [$table, $oldColumn, $newColumn]) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->renameColumn($newColumn, $oldColumn));
        }

        foreach (array_reverse(self::TABLES, true) as $old => $new) {
            Schema::rename($new, $old);
        }
    }
};
