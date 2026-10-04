<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-107 (docs/tasks/P-107-tracked-or-counted.md): a model is either tracked
 * unit by unit or just counted, and exactly one of the two is filled.
 *
 * `tracks_units` is its own flag, never derived from "the model has unit rows":
 * a tracked model whose units are not entered yet would look like a counted one.
 * `fleet_capacity` is how many of the model the shop has, entered by a person,
 * and only for a counted model; for a tracked one it stays NULL and the number
 * is derived from the units. NULL is "unknown", not zero: every migrated model
 * starts there. The name is deliberately not `max_quantity` (that column, now
 * dropped by the next migration, meant "per customer").
 *
 * Self-contained, reads no application code (P-99). Existing rows get
 * `tracks_units = 0` and `fleet_capacity = NULL`; nothing is guessed.
 *
 * down(): drops both columns; refuses first when a counted capacity has been
 * entered or a model is marked tracked, since the old schema has nowhere to
 * keep either.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('catalogue_products', 'tracks_units')) {
            return;
        }

        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->boolean('tracks_units')->default(false)->after('servicing_days');
            $table->unsignedInteger('fleet_capacity')->nullable()->after('tracks_units');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('catalogue_products', 'tracks_units')) {
            return;
        }

        $entered = DB::table('catalogue_products')->whereNotNull('fleet_capacity')->count();
        $tracked = DB::table('catalogue_products')->where('tracks_units', 1)->count();
        if ($entered > 0 || $tracked > 0) {
            throw new RuntimeException(
                "P-107: cannot roll back, {$entered} models have an entered capacity and {$tracked} are tracked unit by unit. "
                .'Dropping the columns would lose that choice.'
            );
        }

        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->dropColumn(['tracks_units', 'fleet_capacity']);
        });
    }
};
