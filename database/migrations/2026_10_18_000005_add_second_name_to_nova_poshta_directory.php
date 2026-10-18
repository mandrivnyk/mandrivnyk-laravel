<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-353-the-directory-fields-come-from-the-tree.md. The carrier names a city and a branch in two
 * languages (legacy reads `Description` and `DescriptionRu` of the same row: novaposhta2Api.class.php:221-222),
 * and the directory of P-343 kept one. `name` stays the Ukrainian one; `name_ru` is the Russian one, nullable:
 * a row the carrier gave no Russian name for keeps showing `name` (Directory counts such rows).
 *
 * Meant for tables that are still empty (nothing was loaded when this was written), so no data is moved:
 * on a filled table the column would also be added, but its rows would show `name` until the next load.
 *
 * Self-contained, reads no class of the application (P-98).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nova_poshta_cities', function (Blueprint $table) {
            $table->string('name_ru', 255)->nullable()->after('name');
            $table->index('name_ru', 'nova_poshta_cities_name_ru_index');
        });

        Schema::table('nova_poshta_branches', function (Blueprint $table) {
            $table->string('name_ru', 255)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('nova_poshta_branches', function (Blueprint $table) {
            $table->dropColumn('name_ru');
        });

        Schema::table('nova_poshta_cities', function (Blueprint $table) {
            $table->dropIndex('nova_poshta_cities_name_ru_index');
            $table->dropColumn('name_ru');
        });
    }
};
