<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-14-product-variants.md, docs/architecture/rental-schema.md
 * "Варіанти товару" / "Запас" — availability **at a supplier**, variant x
 * supplier. Kept apart from `catalogue_variant_stocks` for the same reason
 * documented there.
 *
 * `supplier_id` has no `onDelete()`: the task card leaves the cascade
 * behaviour for suppliers unstated, so this follows the conservative,
 * codebase-wide default of every other reference FK here (no cascade,
 * MariaDB's default RESTRICT) rather than silently dropping supplier stock
 * history when a supplier row is removed. Flagged in the port report.
 *
 * `legacy_id` is deliberately absent even though the document says supplier
 * availability *is* carried over from legacy (132 `shop_stock` rows) — the
 * card's column list for this table does not include it, and E-06 (the ETL
 * card) is where that mapping and its identity column, if any, get decided.
 *
 * The FK constraint and unique index get explicit shortened names: the
 * defaults are 70/81 characters against MariaDB's 64-char identifier limit,
 * confirmed empirically while writing this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_variant_supplier_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_product_variant_id')
                ->constrained('catalogue_product_variants', 'id', 'catalogue_variant_supplier_stocks_variant_id_foreign')
                ->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers');
            $table->unsignedInteger('quantity');
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['catalogue_product_variant_id', 'supplier_id'], 'catalogue_variant_supplier_stocks_variant_supplier_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_variant_supplier_stocks');
    }
};
