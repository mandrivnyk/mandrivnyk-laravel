<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-332: the order of the category tree. Legacy's `shop_category` is a nested set: `left_key` numbers the
 * categories in the order they are walked, so a plain sort on it lists the roots, and every level below,
 * in the order the owner arranged them. `sort` is not that order (legacy has no such column, and the
 * values it holds on dev did not come from the importer), so this is a NEW column and `sort` stays as it
 * is.
 *
 * Nullable on purpose: a category of ours that has no legacy row (the repair category) has no `left_key`.
 * The importer fills the column, so the data comes with `rental:catalogue:import`, not from here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->unsignedInteger('tree_order')->nullable()->after('sort');
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->dropColumn('tree_order');
        });
    }
};
