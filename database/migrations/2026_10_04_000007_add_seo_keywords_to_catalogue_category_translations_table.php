<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-90 (docs/tasks/P-90-category-fields.md): `shop_category.meta_keywords`
 * and its `mylang` uk_UA twin. 10 of the 75 rental categories have ru
 * keywords and 10 have uk ones (measured 2026-10-04; 16 and 10 over all 118).
 *
 * Only on the category: products have no keywords in legacy at all (0 of 489,
 * P-92), so no column was made for them. `text`, because legacy is `text` and
 * a keyword list is not bounded by 255. NULL means "none written"; an empty
 * string is never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_category_translations', function (Blueprint $table) {
            $table->text('seo_keywords')->nullable()->after('seo_description');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_category_translations', function (Blueprint $table) {
            $table->dropColumn('seo_keywords');
        });
    }
};
