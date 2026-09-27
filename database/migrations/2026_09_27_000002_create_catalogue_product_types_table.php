<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-31-attribute-schema.md, docs/decisions/0022-product-attributes.md.
 *
 * `catalogue_product_types` ← legacy `shop_type`
 * (`legacy/prokat/wa-apps/shop/lib/config/db.php`): 40 types in the rental
 * subset (Рюкзаки і сумки, Палатки, Спальники, …), the axis a product's
 * characteristics are drawn from (ADR 0022) — a product's own
 * `catalogue_product_type_id` is added in the next migration, once this
 * table exists to point at.
 *
 * Deviation 5 (task "Що зламано — виправляємо"): legacy `shop_type` has only
 * a numeric `id`, nothing to reference it by stably. `code` is added here —
 * unique, `string(64)` matching the width and uniqueness of
 * `shop_feature.code` (the nearest legacy precedent for a stable string
 * key) and this codebase's own `suppliers.code` convention.
 *
 * Deviation 6: legacy's `shop_type.count` (product-count cache) is not
 * carried over — it is a cache that drifts from reality (measured pattern
 * repeated across `shop_category.count`, `shop_feature.count`); count by
 * query instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_product_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('icon')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();

            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_product_types');
    }
};
