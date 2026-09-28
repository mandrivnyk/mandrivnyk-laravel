<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-34 (docs/tasks/P-34-main-variant.md): "Який із варіантів головний."
 *
 * `shop_product.sku_id` names one SKU as the product's main one — legacy
 * shows *that* variant's price and picks it first, not the cheapest.
 * `catalogue_product_variants` carries no such distinction today (P-14,
 * ADR 0021: variants are equal). `main_variant_id` restores the pointer
 * legacy had, as its own column.
 *
 * Nullable, `ON DELETE SET NULL`: deleting the pointed-to variant must not
 * take the product down with it — same reasoning as
 * `catalogue_products.catalogue_product_type_id` (P-31, still just
 * `->constrained(...)` with MariaDB's default `RESTRICT` there because a
 * *type* with products should block deletion; here the relationship is the
 * other way around, a *product* pointing at one of its own variants, and
 * `catalogue_product_variants.catalogue_product_id` already `CASCADE`s the
 * other direction — deleting the product takes its variants, main one
 * included, and this FK's `SET NULL` only matters when a *variant* is
 * deleted on its own).
 *
 * `shop_product.sku_id` is filled in **200** of the 201 rental products
 * (measured 2026-09-28); of those, **4** point at a `shop_product_skus` row
 * that no longer exists in legacy — a dangling reference, the same shape
 * R-06 found on 40 `shop_product_skus.image_id` rows. `main_variant_id`
 * stays `NULL` for those four rather than inventing a variant; the ETL
 * report names them by `legacy_id`
 * (`VariantImporter::importMainVariants()`, `CatalogueReconciler`).
 *
 * Filled by `rental:catalogue:variants:import`
 * (`VariantImporter::importMainVariants()`), not by `CatalogueImporter`:
 * `main_variant_id` can only be resolved once a matching
 * `catalogue_product_variants` row exists, and `rental:catalogue:import`
 * (which creates `catalogue_products`) runs *before*
 * `rental:catalogue:variants:import` (which creates the variants) — see
 * `docs/tasks/P-34-main-variant.md` and the "Як відновити dev-базу" order in
 * CLAUDE.md. Written unconditionally on every `variants:import` run, the
 * same idiom `CatalogueImporter` uses for `slug`/`video_url` — never
 * conditionally preserved.
 *
 * `down()` only drops the column: nothing else derives from it, so there is
 * nothing to rebuild — the next `rental:catalogue:variants:import` run
 * repopulates it after a re-`migrate`, the same as every other
 * legacy-sourced column here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->foreignId('main_variant_id')
                ->nullable()
                ->after('video_url')
                ->constrained('catalogue_product_variants')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('main_variant_id');
        });
    }
};
