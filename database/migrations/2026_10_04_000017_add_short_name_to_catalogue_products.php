<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-110 (docs/tasks/P-110-short-model-name.md): `catalogue_products.short_name`, the working name of a
 * model as the manager says it ("Alfa 2+1", "Bravo 2 Alu"). One string, not a translation: a model
 * name is the same in any language. NULL means "nobody entered it"; the board then shows the full
 * catalogue name. Nothing fills it: no row is touched, no default, no backfill from the name, the
 * article or prokat_name (all three were measured and rejected in the card).
 *
 * Self-contained, reads no application code (P-99).
 *
 * down(): drops the column. Entered names are lost, so down() refuses while any row holds one and
 * names the number, the way the P-107 rollback does.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('catalogue_products', 'short_name')) {
            return;
        }

        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->string('short_name', 64)->nullable()->after('slug');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('catalogue_products', 'short_name')) {
            return;
        }

        $entered = DB::table('catalogue_products')->whereNotNull('short_name')->count();
        if ($entered > 0) {
            throw new RuntimeException(
                "P-110: cannot roll back, {$entered} products have a short_name entered by a person. "
                .'Dropping the column would lose it; clear the names first if that is meant.'
            );
        }

        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->dropColumn('short_name');
        });
    }
};
