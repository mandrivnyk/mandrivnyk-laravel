<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-17-drop-store-product-id.md, ADR 0021.
 *
 * `store_product_id` was added by `2026_09_22_000004_create_rental_products_table.php`
 * under ADR 0017, on the premise that a rental product would point at a
 * separate store-module product it borrowed "new" variants from. ADR 0021
 * withdrew that premise: a catalogue product carries its own variants,
 * one of them the used one that is both rented and sold, and no separate
 * store record for it will exist. The column was never populated — 201
 * rows, 0 non-null (measured 2026-09-26) — and `CatalogueImporter` only ever
 * wrote an explicit `null` to it.
 *
 * `down()` re-creates the column exactly as it was created (nullable
 * `unsignedBigInteger`, no FK — the Store module's products table still
 * does not exist) and re-adds the index under the same name Laravel's
 * default naming convention already gave it,
 * `catalogue_products_store_product_id_index`. No data to restore — there
 * never was any.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->dropIndex('catalogue_products_store_product_id_index');
            $table->dropColumn('store_product_id');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->unsignedBigInteger('store_product_id')->nullable()->after('deposit_amount');
            $table->index('store_product_id');
        });
    }
};
