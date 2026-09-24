<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/architecture/rental-schema.md, "Каталог"; ADR 0016.
 *
 * A rental product lies in several categories (46% do, measured on the
 * imported set). `rental_products.rental_category_id` stays in place but
 * changes meaning: it is the *canonical* category used for URLs and
 * breadcrumbs, not the only one — see `RentalProduct::canonicalCategory()`
 * and its `saving` invariant. `sort` belongs to the pair (product, category),
 * not to the product: the same item is ordered differently in each category
 * it appears in — 37 of 62 multi-product legacy categories had a hand-tuned
 * order that does not match insertion order.
 *
 * Types and nullability are dictated by the P-05 card, not left to
 * framework defaults, after three earlier cards where a default silently
 * narrowed the data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_category_product', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_product_id')->constrained('rental_products')->cascadeOnDelete();
            $table->foreignId('rental_category_id')->constrained('rental_categories')->cascadeOnDelete();
            $table->unsignedInteger('sort')->default(0);

            $table->unique(['rental_product_id', 'rental_category_id'], 'rental_category_product_product_category_unique');
            $table->index(['rental_category_id', 'sort'], 'rental_category_product_category_sort_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_category_product');
    }
};
