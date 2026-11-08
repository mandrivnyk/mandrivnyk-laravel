<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-643: `catalogue_categories.icon_image` - a picture the owner uploads for a section, which the storefront
 * draws INSTEAD of the built-in glyph.
 *
 * It stands BESIDE `icon` and does not replace it: the set of glyphs (P-632) and the automatic assignment
 * (P-642) go on working, and a section that has both shows the uploaded one. Emptying this column hands the
 * section back to its glyph, which is why the two are separate columns and not one.
 *
 * A path under `public/storage`, like every other picture a person uploads in this project (P-548, P-631).
 *
 * Self-contained, reads no application code (P-99).
 *
 * down(): drops the column, and refuses while any section carries a picture a person uploaded, naming the
 * number - the same stance as P-110, P-620, P-631 and P-638. The files themselves are not this migration's
 * to delete, and a column dropped under them would leave them orphaned with nothing pointing at them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('catalogue_categories', 'icon_image')) {
            return;
        }

        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->string('icon_image')->nullable()->after('icon');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('catalogue_categories', 'icon_image')) {
            return;
        }

        $uploaded = DB::table('catalogue_categories')->whereNotNull('icon_image')->count();
        if ($uploaded > 0) {
            throw new RuntimeException(
                "P-643: cannot roll back, {$uploaded} sections carry an icon a person uploaded. "
                .'Dropping the column would lose the choice and orphan the files; clear them first if that is meant.'
            );
        }

        Schema::table('catalogue_categories', function (Blueprint $table) {
            $table->dropColumn('icon_image');
        });
    }
};
