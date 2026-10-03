<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-96 (docs/tasks/P-96-product-seo-import.md): `seo_description` of a product
 * translation was `varchar(255)`, and legacy has a Ukrainian description of
 * 319 characters (measured 2026-10-03; `mylang`, subtype `meta_description`).
 * The import stopped on it with "Data too long" rather than cutting it.
 * A description is prose, so `text` (as `summary` and `description` already
 * are); nullable stays. Only this one column: `seo_title` fits (legacy max 72)
 * and the category table is not part of the card.
 *
 * down(): back to `varchar(255)`. Fails loudly (strict mode) if a longer value
 * has been stored since, rather than truncating it silently.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_product_translations', fn (Blueprint $table) => $table->text('seo_description')->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('catalogue_product_translations', fn (Blueprint $table) => $table->string('seo_description')->nullable()->change());
    }
};
