<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-14-product-variants.md, docs/architecture/rental-schema.md
 * "Варіанти товару", ADR 0021.
 *
 * A catalogue product has variants; exactly one of them is normally "б/в"
 * and that is the one rented out, the rest are "новий" — both live in the
 * same product, same switcher on the storefront. `condition` is a plain
 * string column with a PHP-enum cast (App\Modules\Rental\Enums\VariantCondition),
 * not a DB ENUM, matching `locations.role` / `fleet_units.status` elsewhere
 * in this schema and P-12's note on the cost of `NOT NULL` DB enums without
 * a default on rollback.
 *
 * Both `article` and `barcode` are optional and independent — legacy has
 * variants with either, both, or neither (measured 2026-09-24: 61 both, 318
 * article only, 217 barcode only, 68 neither) — so neither can be the sole
 * identifier.
 *
 * `catalogue_product_id` cascades on delete per the task card explicitly;
 * deleting a product must take its variants (and, transitively, their
 * translations and stock rows) with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_product_id')->constrained('catalogue_products')->cascadeOnDelete();
            $table->string('condition');
            $table->string('article', 64)->nullable();
            $table->string('barcode', 64)->nullable();
            $table->decimal('price', 15, 2)->nullable();
            $table->boolean('is_available')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();

            $table->index(['catalogue_product_id', 'sort']);
            $table->index('article');
            $table->index('barcode');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_product_variants');
    }
};
