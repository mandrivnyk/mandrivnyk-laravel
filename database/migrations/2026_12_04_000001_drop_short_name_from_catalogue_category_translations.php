<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-654 (the owner, 03.12): the short label of a CATEGORY is withdrawn as a feature, column and all.
 *
 * P-620 added it on 04.11 because his mockup's catalogue tree was short words - «Намети» where the section
 * is «Прокат наметів». Two months of it showed the cost. Only some sections ever had one typed, so the menu
 * read as a mixture - «Намети» beside «Прокат тентів…» - and a one-word anchor is worth less to a search
 * engine than the key phrase the full name already is. Everywhere a section is named, it is now named in
 * full, so nothing reads this column any more.
 *
 * The column goes rather than staying empty: a column nothing writes and nothing reads is a question the
 * next reader has to answer twice, and the names it held are reproducible - they were a seeder's seven
 * words, not anybody's data.
 *
 * The short name of a PRODUCT (`catalogue_products.short_name`, P-110/P-257 - the board, the fleet map) is
 * a different feature with different consumers and is untouched here.
 *
 * Self-contained, reads no application code (P-99).
 *
 * down(): puts the column back, nullable and empty, exactly as 2026_11_04_000001 created it. The words are
 * not restored: they were the owner's seven, and they live in that card and in git, not in this file.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('catalogue_category_translations', 'short_name')) {
            return;
        }

        Schema::table('catalogue_category_translations', function (Blueprint $table) {
            $table->dropColumn('short_name');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('catalogue_category_translations', 'short_name')) {
            return;
        }

        Schema::table('catalogue_category_translations', function (Blueprint $table) {
            $table->string('short_name', 64)->nullable()->after('name');
        });
    }
};
