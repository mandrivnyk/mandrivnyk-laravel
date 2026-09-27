<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * docs/tasks/P-35-schema-tidy.md, item 3;
 * docs/migration/10-legacy-audit.md, "Що можна покращити структурно":
 * "Два різні стилі pivot: `catalogue_category_product` має сурогатний
 * `id`, а `catalogue_type_attribute` (P-31) — складений первинний ключ.
 * Один із двох зайвий." P-31 already chose the composite style
 * (`2026_09_27_000007_create_catalogue_type_attribute_table.php`: "первинний
 * ключ по парі, як у легасі"), so this migration drops the surrogate `id`
 * here and promotes the existing `(catalogue_product_id,
 * catalogue_category_id)` unique pair to the primary key.
 *
 * `catalogue_variant_image` has the same surrogate-`id` shape (two FKs +
 * `sort`, no timestamps) and would round out the same fix, but the audit
 * report names only `catalogue_category_product` as the example, and the
 * card is explicit its list of three is not to be expanded ("картка
 * прямо забороняє розширювати перелік"). Left as-is; named in the port
 * report as the same open question, unresolved because it was never
 * named here.
 *
 * Checked before writing this migration that nothing in the working code
 * depends on this pivot's own `id` (grepped `app/` and `tests/` for it):
 * `CatalogueCategory::products()` and `CatalogueProduct::categories()`
 * both call `->withPivot('sort')` only, never `'id'`;
 * `CategoryMembership::add()`/`remove()` (the P-09 bulk actions) work
 * through `attach()`/`detach()` and `WHERE (catalogue_category_id,
 * catalogue_product_id)` lookups; `CatalogueImporter`, `CatalogueReconciler`,
 * `DeletionGuard` and `CategoryBulkWarnings` all query by the two FK
 * columns. No application code changes accompany this migration.
 *
 * `catalogue_category_product_category_sort_index` on
 * `(catalogue_category_id, sort)` is untouched: it is the supporting
 * index for the `catalogue_category_id` foreign key (the new primary key
 * only covers `catalogue_category_id` when it is the *second* column, not
 * a usable leftmost prefix) and for every "products in this category, in
 * `sort` order" query (`RentalCatalogue`, `CategoryMembership`).
 * `catalogue_product_id`'s foreign key is covered by the new primary key
 * itself, which leads with that column.
 *
 * Everything runs as **one** combined `ALTER TABLE`, not several separate
 * `Schema::table()` calls, for two independent reasons hit empirically
 * against `mandrivnyk_app_dev` while writing this migration (the first
 * attempt split them and failed both ways):
 *
 * - MariaDB refuses to drop a `PRIMARY KEY` while an `AUTO_INCREMENT`
 *   column still depends on it ("Incorrect table definition; there can be
 *   only one auto column and it must be defined as a key") unless the
 *   `AUTO_INCREMENT` column is dropped in the very same statement;
 * - MariaDB also refuses to drop the old unique index in a statement of
 *   its own first: "Cannot drop index ...: needed in a foreign key
 *   constraint" (`catalogue_category_product_catalogue_product_id_foreign`
 *   has no other supporting index until the new primary key exists). The
 *   new primary key has to be added in the *same* statement that drops
 *   the index it replaces as that FK's support.
 *
 * `down()` reverses the same way: one statement drops the composite
 * primary key, re-adds `id` as an `AUTO_INCREMENT` primary key, and
 * restores the old unique index — under its original name
 * (`catalogue_category_product_product_category_unique`, matching
 * `2026_09_24_000001_create_rental_category_product_table.php` before the
 * P-13 rename touched its name) — all three in the one statement, for the
 * same reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE catalogue_category_product '.
            'DROP INDEX catalogue_category_product_product_category_unique, '.
            'DROP PRIMARY KEY, '.
            'DROP COLUMN id, '.
            'ADD PRIMARY KEY (catalogue_product_id, catalogue_category_id)'
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE catalogue_category_product '.
            'DROP PRIMARY KEY, '.
            'ADD COLUMN id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT FIRST, '.
            'ADD PRIMARY KEY (id), '.
            'ADD UNIQUE KEY catalogue_category_product_product_category_unique (catalogue_product_id, catalogue_category_id)'
        );
    }
};
