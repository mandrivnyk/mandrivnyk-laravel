<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rental-specific blurb shown under the description: what the kit includes,
 * specifications, handover conditions. In the legacy this is
 * `shop_prokat.prokat_extra_info`, filled in for 153 of 201 configurations
 * (docs/architecture/rental-schema.md).
 *
 * Added after the schema was first built: the column was written into the
 * schema document while preparing the catalogue ETL card, by which time
 * P-02 had already created the tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_product_translations', function (Blueprint $table) {
            $table->text('extra_info')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('rental_product_translations', function (Blueprint $table) {
            $table->dropColumn('extra_info');
        });
    }
};
