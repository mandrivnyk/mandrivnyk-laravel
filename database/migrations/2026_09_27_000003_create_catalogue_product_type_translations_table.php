<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-31-attribute-schema.md.
 *
 * Deviation 4 ("Що зламано — виправляємо"): legacy `shop_type.name` is a
 * single column, the Ukrainian name living beside the schema in the
 * `mylang` plugin table. Here the translation is a first-class table, same
 * shape as every other entity+translations pair in this schema
 * (`catalogue_product_translations`, `catalogue_variant_translations`).
 *
 * No `legacy_id`: the `(catalogue_product_type_id, locale)` unique pair is
 * itself the ETL's idempotency key, same as every other translations table
 * in this schema (`docs/architecture/rental-schema.md`: "Таблиці перекладів
 * `legacy_id` не мають і не потребують").
 *
 * FK/unique constraint names are explicitly shortened
 * (`..._type_id_...` rather than `..._catalogue_product_type_id_...`):
 * the straightforward names exceed MariaDB's 64-char identifier limit,
 * confirmed empirically while writing this migration — the same trim
 * applied to `catalogue_variant_translations` and
 * `catalogue_variant_stocks`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_product_type_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_product_type_id')
                ->constrained('catalogue_product_types', 'id', 'catalogue_product_type_translations_type_id_foreign')
                ->cascadeOnDelete();
            $table->string('locale', 5);
            $table->string('name');
            $table->timestamps();

            $table->unique(
                ['catalogue_product_type_id', 'locale'],
                'catalogue_product_type_translations_type_id_locale_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_product_type_translations');
    }
};
