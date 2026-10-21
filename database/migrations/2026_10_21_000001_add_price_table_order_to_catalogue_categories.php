<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-407: the order of the category blocks in the rental price table. Legacy keeps it in
 * `shop_category.sort_price_table` (int, nullable, default 100; read only by
 * `showProkatPricesTable`, shopProkat.plugin.php:991). `sort` is not that order (nothing in legacy
 * feeds it) and `tree_order` is the nested-set walk, which is another thing the owner arranged, so
 * this is a NEW column.
 *
 * Nullable on purpose: a category without a value (made by hand after the import, or the repair
 * category) has no place the data gives it, and the table puts it after every category that has one
 * (see RentalPriceTable). The importer fills the column, so the data comes with
 * `rental:catalogue:import`, not from here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->unsignedInteger('price_table_order')->nullable()->after('tree_order');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->dropColumn('price_table_order');
        });
    }
};
