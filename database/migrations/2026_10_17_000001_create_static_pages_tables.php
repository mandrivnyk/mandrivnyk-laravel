<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-308-the-static-pages-have-no-table.md.
 *
 * `static_pages` + `static_page_translations` <- legacy `shop_page`. In legacy a row is a
 * LANGUAGE, not a page: `route = '*'` is Russian, `route = 'ua/*'` is Ukrainian, and the
 * slugs of a pair differ (`o-nas/` / `pro-nas/`), so the translation carries its own slug.
 * That departs from ADR 0009 ("slug is shared") and is forced by the data: the addresses
 * are frozen by ADR 0006. Nothing in the source says which Russian row pairs with which
 * Ukrainian one; the pairing is a list in `PageImporter`.
 *
 * Structure fixed, content untouched: `status` becomes a boolean, `content` and every
 * text come across byte for byte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('static_pages', function (Blueprint $table) {
            $table->id();
            // The id of the page's primary legacy row: the Russian one, or the Ukrainian one
            // when there is no Russian row.
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->boolean('is_published')->default(false);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('static_page_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('static_page_id')
                ->constrained('static_pages', 'id', 'static_page_translations_page_id_foreign')
                ->cascadeOnDelete();
            $table->string('locale', 5);
            $table->string('slug');
            $table->string('name');
            $table->string('title')->default('');
            $table->mediumText('content');
            // The id of this language's own legacy row.
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();

            $table->unique(['static_page_id', 'locale'], 'static_page_translations_page_id_locale_unique');
            $table->unique(['locale', 'slug'], 'static_page_translations_locale_slug_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('static_page_translations');
        Schema::dropIfExists('static_pages');
    }
};
