<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-31-attribute-schema.md.
 *
 * Deviation 4 ("Що зламано — виправляємо"): legacy `shop_feature.name` is a
 * single column; the Ukrainian name lives in the `mylang` plugin table
 * beside the schema, not in it (91% coverage of the rental subset,
 * `docs/migration/09-product-features.md` section 7). Here the name is a
 * first-class translation row, matching every other entity in this schema.
 *
 * No `legacy_id` — the `(catalogue_attribute_id, locale)` unique pair is
 * the idempotency key, same as every other translations table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_attribute_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_attribute_id')
                ->constrained('catalogue_attributes', 'id', 'catalogue_attribute_translations_attribute_id_foreign')
                ->cascadeOnDelete();
            $table->string('locale', 5);
            $table->string('name');
            $table->timestamps();

            $table->unique(
                ['catalogue_attribute_id', 'locale'],
                'catalogue_attribute_translations_attribute_id_locale_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_attribute_translations');
    }
};
