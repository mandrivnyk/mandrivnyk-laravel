<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

    /**
     * P-409. Rolling this back narrows three columns, and what MariaDB does about it depends on
     * `sql_mode`, not on us (measured 2026-10-21 on 11.8.9, one product with no category, one summary of 640
     * characters, one product with a NULL `article`):
     *
     * - strict (the application's own connection): the ALTER is refused, `1406 Data too long` for
     *   `summary`, `1265 Data truncated` for a NULL under NOT NULL;
     * - not strict (`NO_ENGINE_SUBSTITUTION` only, which is what a bare `mariadb` client gives): exit 0 and
     *   the data is changed in silence — `summary` cut to 255 characters, `article` NULL turned into '',
     *   `rental_category_id` NULL turned into 0, a category that does not exist.
     *
     * So the refusal is made here, before the first ALTER, whatever the mode:
     *
     * - `summary` longer than 255 characters: refuse. Up to 640 characters are the very reason `up()` exists,
     *   and nothing here may decide which part of a description is dropped;
     * - `rental_category_id` NULL: refuse. A category is a reference; there is no value to invent;
     * - `article` NULL: filled with '' and rolled back. By the time this runs the later migration
     *   2026_09_25_000007 has already dropped `article` and its own `down()` has brought it back empty (NULL in
     *   every row), so refusing would make every rollback past this file impossible while losing nothing.
     *
     * Nothing is changed unless all checks pass.
     */
    public function down(): void
    {
        $long = DB::table('rental_product_translations')->whereRaw('char_length(summary) > 255')->count();
        $orphans = DB::table('rental_products')->whereNull('rental_category_id')->count();

        $problems = [];
        if ($long > 0) {
            $problems[] = "{$long} row(s) of rental_product_translations have a summary longer than 255 characters "
                .'(shorten them or move them elsewhere first)';
        }
        if ($orphans > 0) {
            $problems[] = "{$orphans} row(s) of rental_products have no rental_category_id "
                .'(give them a category or delete them first)';
        }
        if ($problems !== []) {
            throw new RuntimeException(
                'Cannot roll back 2026_09_23_000002_fix_rental_catalogue_column_types without losing data: '
                .implode('; ', $problems).'. Nothing was changed.'
            );
        }

        DB::table('rental_products')->whereNull('article')->update(['article' => '']);

        Schema::table('rental_product_translations', function (Blueprint $table) {
            $table->string('summary')->nullable()->change();
        });

        Schema::table('rental_products', function (Blueprint $table) {
            $table->unsignedBigInteger('rental_category_id')->nullable(false)->change();
            $table->string('article')->nullable(false)->change();
        });
    }
};
