<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Three defects the first catalogue ETL exposed, all of them cases where the
 * schema document named a column but not its type or nullability, so the
 * default silently narrowed the data (docs/architecture/rental-schema.md):
 *
 * - summary was string(255); 53 legacy summaries are longer, up to 640 chars;
 * - rental_category_id was mandatory, but three of 201 rental products have
 *   no category in the legacy and were dropped from the import;
 * - article was mandatory, yet Shop-Script keeps articles on SKUs and 179 of
 *   201 products have several, so there is often no single value to take.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_product_translations', function (Blueprint $table) {
            $table->text('summary')->nullable()->change();
        });

        Schema::table('rental_products', function (Blueprint $table) {
            $table->unsignedBigInteger('rental_category_id')->nullable()->change();
            $table->string('article')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('rental_product_translations', function (Blueprint $table) {
            $table->string('summary')->nullable()->change();
        });

        Schema::table('rental_products', function (Blueprint $table) {
            $table->unsignedBigInteger('rental_category_id')->nullable(false)->change();
            $table->string('article')->nullable(false)->change();
        });
    }
};
