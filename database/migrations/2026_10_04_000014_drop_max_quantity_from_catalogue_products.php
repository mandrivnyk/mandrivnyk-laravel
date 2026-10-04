<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-107: `catalogue_products.max_quantity` goes. It came from the legacy
 * plugin's `maximum_quantity` and meant "how many one customer may take", not
 * "how many we own"; it was 0 in all 190 products (measured 2026-10-04) and
 * nothing in the application read it (only the importer wrote it, the
 * reconciler summed it and the admin form showed it). A column that looks like
 * a capacity and is not one is a trap beside the new `fleet_capacity`.
 *
 * Self-contained (P-99). up() refuses if any row holds a non-zero value:
 * dropping would destroy it, and the card measured zero.
 *
 * down(): puts the column back as it was, `unsigned int NOT NULL`, with 0 in
 * every row (the value the legacy data had) and no default, as in the original.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('catalogue_products', 'max_quantity')) {
            return;
        }

        $nonZero = DB::table('catalogue_products')->where('max_quantity', '!=', 0)->count();
        if ($nonZero > 0) {
            throw new RuntimeException("P-107: cannot drop max_quantity, {$nonZero} products hold a non-zero value.");
        }

        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->dropColumn('max_quantity');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('catalogue_products', 'max_quantity')) {
            return;
        }

        Schema::table('catalogue_products', function (Blueprint $table) {
            $table->unsignedInteger('max_quantity')->default(0)->after('min_rental_days');
        });
        DB::statement('ALTER TABLE catalogue_products ALTER COLUMN max_quantity DROP DEFAULT');
    }
};
