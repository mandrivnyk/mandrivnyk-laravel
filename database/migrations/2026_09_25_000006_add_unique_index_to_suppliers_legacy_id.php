<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/E-06-product-variants-etl.md, "Одна правка схеми, без якої
 * імпорт не ідемпотентний".
 *
 * `2026_09_25_000001_create_suppliers_table` left `suppliers.legacy_id`
 * nullable + plain index, read literally from the P-14 card, which marked
 * it "nullable" without "unique" (unlike `catalogue_product_variants.legacy_id`,
 * explicitly "nullable, unique"). Without a unique constraint,
 * `VariantImporter`'s `Supplier::updateOrCreate(['legacy_id' => ...], ...)`
 * is not idempotent under a race, and a second import run after a partial
 * failure could in principle create a second "Terra Incognita" rather than
 * updating the first. MariaDB allows any number of NULLs in a unique
 * index, so this does not block hand-created suppliers with no legacy
 * origin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropIndex(['legacy_id']);
            $table->unique('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropUnique(['legacy_id']);
            $table->index('legacy_id');
        });
    }
};
