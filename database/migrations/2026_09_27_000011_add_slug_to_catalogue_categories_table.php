<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-32 (docs/tasks/P-32-category-urls.md).
 *
 * `catalogue_categories` had no address column at all, even though
 * `catalogue_products.slug` does — CLAUDE.md requires storefront URLs to be
 * preserved 1:1, and there was nothing here to build one from.
 *
 * Two measurements gate the design (measured 2026-09-27, against the 75
 * rental categories `LegacyCatalogueRepository::categories()` returns,
 * `legacy_id`s 12,40-121 minus gaps, 49,53,56,63-68):
 * - `shop_category.full_url` equals the ancestors' `url` segments (own
 *   `url` included) joined with `/`, no trailing slash, for **75 of 75**
 *   rows — no manual override exists anywhere in the rental branches. A
 *   separate `full_url` column would carry zero rows of information beyond
 *   what the tree already encodes, so this migration adds only `slug` (the
 *   segment, `shop_category.url` unchanged); the full path is derived from
 *   `parent_id` at read time, the same way the tree shape itself already
 *   is. Checked against all 118 `shop_category` rows too (not just the 75
 *   in scope), same result: 0 overrides anywhere in the table.
 * - `shop_category.url` is unique **globally** across all 118 categories,
 *   not just within a parent — 0 duplicates either way it's sliced, so a
 *   global unique index is what the data supports, not a narrower
 *   per-parent one.
 *
 * `slug` is nullable, matching `legacy_id`: a category a human creates by
 * hand (`CatalogueReconciler`'s `legacy_id IS NULL` rows, E-03) has no
 * legacy `url` to carry over and must not be forced to invent one just to
 * satisfy a NOT NULL constraint — MariaDB's unique index still allows any
 * number of NULLs. `CatalogueImporter` fills every owned row unconditionally
 * on every run, the same way it already fills `catalogue_products.slug` from
 * `shop_product.url` (see that importer's docblock on what "idempotent"
 * means for a column with a legacy source — always overwritten from legacy,
 * never conditionally preserved, unlike `sort`, which legacy has no source
 * for at all and the importer never touches).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->string('slug')->nullable()->unique()->after('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropColumn('slug');
        });
    }
};
