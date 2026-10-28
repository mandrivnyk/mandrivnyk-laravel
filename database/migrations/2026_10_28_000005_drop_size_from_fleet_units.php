<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-544: `fleet_units.size` ("Розмір (нотатка обліку)") duplicates the unit's variant, and since P-538 nothing
 * reads it. The column is dropped only when it is empty, and the migration proves that itself instead of
 * leaning on a count taken on some earlier day. A unit whose size says something has to get its variant
 * NAMED BY A PERSON first: the variant is never guessed from the size. `size` is a text column, so "filled"
 * is `!= ''` - never `!= 0`, which MySQL reads with the text turned into zero.
 *
 * down() brings the column back as the P-101 left it: varchar(255), nullable, no default.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('fleet_units', 'size')) {
            return;
        }

        $filled = DB::table('fleet_units')->whereNotNull('size')->where('size', '!=', '')->count();
        if ($filled > 0) {
            throw new RuntimeException("P-544: fleet_units.size is filled in {$filled} row(s); the column is not dropped. Name the variant of each of those units in the unit card first (never guess it from the size), clear the size, then run this again - nothing is lost silently.");
        }

        Schema::table('fleet_units', function (Blueprint $table): void {
            $table->dropColumn('size');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('fleet_units', 'size')) {
            return;
        }

        Schema::table('fleet_units', function (Blueprint $table): void {
            $table->string('size')->nullable()->after('inventory_no');
        });
    }
};
