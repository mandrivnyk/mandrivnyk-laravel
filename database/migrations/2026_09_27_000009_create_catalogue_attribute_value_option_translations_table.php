<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-31-attribute-schema.md.
 *
 * Deviation 4: legacy value translations live in `mylang`
 * (`type='feature_value'`), at only 36% coverage for `varchar` values used
 * by the rental subset (`docs/migration/09-product-features.md` section 7,
 * "36 % перекладів значень проти 91 % у назв характеристик"). Here it is a
 * first-class table; the low coverage is a data-completeness fact for the
 * ETL card to report, not something this schema fixes by construction.
 *
 * No `legacy_id` — `(catalogue_attribute_value_option_id, locale)` is the
 * idempotency key, same as every other translations table in this schema.
 *
 * FK/unique constraint names are explicitly shortened
 * (`..._option_id_...` rather than
 * `..._catalogue_attribute_value_option_id_...`): the straightforward
 * unique-index name alone is 95 characters against MariaDB's 64-char
 * identifier limit, confirmed empirically while writing this migration —
 * by far the longest name in this card, given the column's own length.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_attribute_value_option_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_attribute_value_option_id')
                ->constrained('catalogue_attribute_value_options', 'id', 'catalogue_attr_value_option_translations_option_id_foreign')
                ->cascadeOnDelete();
            $table->string('locale', 5);
            $table->string('value');
            $table->timestamps();

            $table->unique(
                ['catalogue_attribute_value_option_id', 'locale'],
                'catalogue_attr_value_option_translations_option_id_locale_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_attribute_value_option_translations');
    }
};
