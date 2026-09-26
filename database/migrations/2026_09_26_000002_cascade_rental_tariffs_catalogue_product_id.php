<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-23 (docs/tasks/P-23-delete-product.md).
 *
 * `rental_tariffs.catalogue_product_id` was RESTRICT since
 * `2026_09_22_000007_create_rental_tariffs_table` (renamed onto
 * `catalogue_products` by `2026_09_24_000004_rename_rental_catalogue_tables_to_catalogue`,
 * which preserved the "no onDelete" default). That default is wrong: a
 * tariff is part of a product, exactly like its translation or its variants
 * — not operational history like a fleet unit, an occupancy row, or a
 * booking, all three of which stay RESTRICT on purpose. Its tiers
 * (`rental_tariff_tiers`) already cascade from the tariff
 * (`2026_09_22_000008_create_rental_tariff_tiers_table`), so this migration
 * completes the chain: delete a product, and its tariff and tiers go with
 * it.
 *
 * Every product in the current dataset has exactly one tariff (201 products,
 * 201 tariffs, measured 2026-09-26), so this had silently made every product
 * delete fail with a raw QueryException — see the task card for the
 * traceback.
 *
 * The constraint name does not change
 * (`rental_tariffs_catalogue_product_id_foreign`, the name the 000004 rename
 * migration gave it) — only its `ON DELETE` rule does.
 *
 * `down()` restores RESTRICT by re-adding the foreign key with no `onDelete`
 * call, exactly as it was defined before this migration — MariaDB's default
 * or an explicit `RESTRICT` (`->restrictOnDelete()`) are the same rule, and
 * omitting the call matches how the migration read before this card touched
 * it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_tariffs', function (Blueprint $table) {
            $table->dropForeign('rental_tariffs_catalogue_product_id_foreign');
            $table->foreign('catalogue_product_id', 'rental_tariffs_catalogue_product_id_foreign')
                ->references('id')->on('catalogue_products')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rental_tariffs', function (Blueprint $table) {
            $table->dropForeign('rental_tariffs_catalogue_product_id_foreign');
            $table->foreign('catalogue_product_id', 'rental_tariffs_catalogue_product_id_foreign')
                ->references('id')->on('catalogue_products');
        });
    }
};
