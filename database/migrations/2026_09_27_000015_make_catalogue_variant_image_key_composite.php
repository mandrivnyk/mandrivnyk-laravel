<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * P-35 (docs/tasks/P-35-schema-tidy.md), continued after review.
 *
 * `catalogue_variant_image` was the one join table left in the older
 * `id()` + unique-pair shape after P-35 gave `catalogue_category_product`
 * the composite key `catalogue_type_attribute` had chosen (P-31). It was
 * left alone in that pass on purpose — the audit
 * (`docs/migration/10-legacy-audit.md`) named only that one pair, and the
 * card forbids widening its own scope — and the owner then asked for this
 * one too, so the schema now has a single pivot style rather than two.
 *
 * Nothing read the surrogate `id`: both sides are `belongsToMany` with
 * `withPivot('sort')` (`CatalogueProductVariant::images()`,
 * `CatalogueImage::variants()`), the ETL writes the pair with
 * `updateOrInsert` on the two foreign keys, and the reconciliation counts
 * rows. No working code changes with this migration.
 *
 * One combined `ALTER TABLE`, for the same two MariaDB reasons as
 * `..._make_catalogue_category_product_key_composite`: the `PRIMARY KEY`
 * cannot be dropped while the `AUTO_INCREMENT` column still exists, and
 * the unique index cannot be dropped on its own while it is the index
 * backing the `catalogue_product_variant_id` foreign key. Inside one
 * statement MariaDB re-points that foreign key at the new primary key,
 * whose leftmost column is the same (`catalogue_variant_image_variant_id_sort_index`
 * would serve as well).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE catalogue_variant_image '.
            'DROP INDEX catalogue_variant_image_variant_id_image_id_unique, '.
            'DROP PRIMARY KEY, '.
            'DROP COLUMN id, '.
            'ADD PRIMARY KEY (catalogue_product_variant_id, catalogue_image_id)'
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE catalogue_variant_image '.
            'DROP PRIMARY KEY, '.
            'ADD COLUMN id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT FIRST, '.
            'ADD PRIMARY KEY (id), '.
            'ADD UNIQUE KEY catalogue_variant_image_variant_id_image_id_unique '.
            '(catalogue_product_variant_id, catalogue_image_id)'
        );
    }
};
