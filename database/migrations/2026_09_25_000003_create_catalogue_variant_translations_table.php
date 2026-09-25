<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-14-product-variants.md, docs/architecture/rental-schema.md
 * "Варіанти товару".
 *
 * The variant's name ("Колір: хакі, Стан: новий") is bilingual and
 * hand-edited per locale, so it lives here rather than as a column on
 * `catalogue_product_variants` — same shape as `catalogue_product_translations`
 * and `catalogue_category_translations`. Cascades on delete for the same
 * reason those two do: a variant cannot outlive orphaned translations.
 *
 * The FK constraint and unique index get explicit shortened names
 * (`..._variant_id_...` rather than `..._catalogue_product_variant_id_...`):
 * the straightforward names are 67/55 characters against MariaDB's 64-char
 * identifier limit, confirmed empirically while writing this migration —
 * the same trim P-13 applied to the other translation tables' `(*_id,
 * locale)` uniques.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_variant_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_product_variant_id')
                ->constrained('catalogue_product_variants', 'id', 'catalogue_variant_translations_variant_id_foreign')
                ->cascadeOnDelete();
            $table->string('locale', 5);
            $table->string('name');
            $table->timestamps();

            $table->unique(['catalogue_product_variant_id', 'locale'], 'catalogue_variant_translations_variant_id_locale_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_variant_translations');
    }
};
