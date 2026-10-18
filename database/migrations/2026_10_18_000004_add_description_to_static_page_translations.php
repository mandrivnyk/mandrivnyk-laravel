<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-346-static-pages-have-no-titles-of-their-own.md.
 *
 * The page's own meta description: legacy `shop_page_params` row `description` (one per page, empty on
 * 14 of the 15 published pages, filled on the Ukrainian FAQ). Empty stays empty: the storefront then
 * speaks the `page` mask of the titlemask plugin. Nullable, no default - the column is not a text of
 * the page and an absent value is not an empty one that the ETL has seen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('static_page_translations', function (Blueprint $table) {
            $table->text('description')->nullable()->after('title');
        });
    }

    public function down(): void
    {
        Schema::table('static_page_translations', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
