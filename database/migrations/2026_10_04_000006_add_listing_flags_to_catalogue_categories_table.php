<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-90 (docs/tasks/P-90-category-fields.md): two switches of a category that
 * legacy keeps and the schema had nowhere to put.
 *
 * `includes_subcategory_products` <- `shop_category.include_sub_categories`:
 * the listing of the category also shows the products of its descendants.
 * Legacy reads it in `shopProductsCollection` (lines 470 and 495). 8 of the
 * 75 rental categories have it (measured 2026-10-04; 11 of all 118).
 *
 * `show_on_homepage` <- the category *parameter* `show_on_homepage=1`
 * (`shop_category_params`), 12 rental categories. The column
 * `shop_category.show_main_page` is deliberately NOT the source: no code in
 * `legacy/prokat` reads it, the two sets do not overlap at all, and the theme
 * (`home.html`, setting `show_categories_on_homepage = selected`) reads only
 * the parameter. See the P-90 report; which one the owner means is theirs.
 *
 * Both are plain booleans, `false` by default: a category made by hand does
 * not turn either on. No `enum`, no counters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->boolean('includes_subcategory_products')->default(false)->after('is_active');
            $table->boolean('show_on_homepage')->default(false)->after('includes_subcategory_products');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->dropColumn(['includes_subcategory_products', 'show_on_homepage']);
        });
    }
};
