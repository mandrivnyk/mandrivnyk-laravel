<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-111 (docs/tasks/P-111-drag-to-reorder.md): `catalogue_products.board_sort`, the place of a model among
 * its tab's models on the occupancy board, set by dragging. NULL means "nobody placed it": the board then
 * puts the model after the placed ones, by name. Nothing fills it: no row is touched, no default, no
 * backfill from the name or from any other source. The number is never typed: the drag writes 1..N.
 *
 * It is a column on the product, not a table beside it, so the board reads it in the products query it
 * already runs (no extra query). Read by the board and written by the screen that orders the models, nowhere else.
 *
 * Self-contained, reads no application code (P-99).
 *
 * down(): drops the column. Placed models would lose their order, so down() refuses while any row holds
 * one and names the number, the way the P-110 rollback does.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('catalogue_products', 'board_sort')) {
            return;
        }

        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->unsignedSmallInteger('board_sort')->nullable()->after('short_name');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('catalogue_products', 'board_sort')) {
            return;
        }

        $placed = DB::table('catalogue_products')->whereNotNull('board_sort')->count();
        if ($placed > 0) {
            throw new RuntimeException(
                "P-111: cannot roll back, {$placed} products have a board order set by a person. "
                .'Dropping the column would lose it; the order would have to be set again.'
            );
        }

        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->dropColumn('board_sort');
        });
    }
};
