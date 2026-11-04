<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-620 (the owner's review of 04.11): `catalogue_category_translations.short_name` - the name of a section
 * as the side catalogue says it («Намети» beside the full «Прокат наметів»). The owner asked for the compact
 * tree of his mockup; the shape of the tree was already right, and what was long were the NAMES.
 *
 * On the translations table and not beside the slug, which is where the product's short name sits (P-110):
 * a model is called the same in any language, a section is not.
 *
 * NULL means nobody has entered one, and then the full name is shown. Nothing fills it here: the names are
 * the owner's words, and they come from a seeder he can read (`CategoryShortNamesSeeder`).
 *
 * Self-contained, reads no application code (P-99).
 *
 * down(): drops the column, and refuses while any row holds a name a person typed, naming the number - the
 * same stance as P-110.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('catalogue_category_translations', 'short_name')) {
            return;
        }

        Schema::table('catalogue_category_translations', function (Blueprint $table) {
            $table->string('short_name', 64)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('catalogue_category_translations', 'short_name')) {
            return;
        }

        $entered = DB::table('catalogue_category_translations')->whereNotNull('short_name')->count();
        if ($entered > 0) {
            throw new RuntimeException(
                "P-620: cannot roll back, {$entered} category translations have a short_name entered by a person. "
                .'Dropping the column would lose it; clear the names first if that is meant.'
            );
        }

        Schema::table('catalogue_category_translations', function (Blueprint $table) {
            $table->dropColumn('short_name');
        });
    }
};
