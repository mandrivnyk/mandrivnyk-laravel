<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-92-product-tags-keywords.md. Same shape as every translations
 * table here: the `(tag, locale)` unique pair is the idempotency key, so no
 * `legacy_id`. A missing Ukrainian name is a missing row, never an empty one
 * (ADR 0009).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_tag_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalogue_tag_id')
                ->constrained('catalogue_tags', 'id', 'catalogue_tag_translations_tag_id_foreign')
                ->cascadeOnDelete();
            $table->string('locale', 5);
            $table->string('name');
            $table->timestamps();

            $table->unique(['catalogue_tag_id', 'locale'], 'catalogue_tag_translations_tag_id_locale_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_tag_translations');
    }
};
