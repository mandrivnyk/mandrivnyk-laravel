<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-112 (docs/tasks/P-112-category-texts.md): `seo_description` of a category
 * translation was `varchar(255)`, and legacy has a Ukrainian `meta_description`
 * of 292 characters (measured 2026-10-04; `mylang`, type=category). The value
 * must arrive whole, so the column becomes `text` — as it already is on
 * `catalogue_product_translations` (P-96). Nullable stays.
 *
 * down(): back to `varchar(255)`. Fails loudly (strict mode) if a longer value
 * has been stored since, rather than truncating it silently.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_category_translations', fn (Blueprint $table) => $table->text('seo_description')->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('catalogue_category_translations', fn (Blueprint $table) => $table->string('seo_description')->nullable()->change());
    }
};
