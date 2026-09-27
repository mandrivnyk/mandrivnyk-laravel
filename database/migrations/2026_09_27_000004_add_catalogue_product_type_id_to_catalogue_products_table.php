<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-31-attribute-schema.md: "`catalogue_products.catalogue_product_type_id`
 * — nullable, `RESTRICT` на видалення типу: тип із товарами не видаляється,
 * як категорія з товарами (`P-24`, `P-27`)."
 *
 * `RESTRICT` is not called explicitly (`->restrictOnDelete()`) — no
 * `onDelete()` call at all — matching this schema's existing convention for
 * "block, don't cascade" FKs: `catalogue_products.catalogue_category_id`
 * itself (`2026_09_22_000004_create_rental_products_table`, still just
 * `->constrained('rental_categories')` with no delete rule) and every
 * `locations` FK cited in `catalogue_variant_stocks`'s docblock rely on
 * MariaDB's default (`RESTRICT`/`NO ACTION`) the same way.
 *
 * Nullable: a product's type is optional data, same reasoning as
 * `catalogue_category_id` before it — not every product need have one
 * assigned, and forcing the column would block any product row that
 * predates typing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->foreignId('catalogue_product_type_id')
                ->nullable()
                ->after('catalogue_category_id')
                ->constrained('catalogue_product_types');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('catalogue_product_type_id');
        });
    }
};
