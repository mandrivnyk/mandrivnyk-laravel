<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-343-the-nova-poshta-directory.md. Our own copy of the cities and branches of Nova Poshta, so
 * that the checkout never asks the carrier's server while a visitor waits.
 *
 * Both tables are keyed by the carrier's `Ref` (a 36-character uuid), not by the name: a name changes, the
 * key does not. A city is kept only if it has a working branch (the load derives cities from branches).
 * `load_id` names the load that last saw the row; a finished load deletes the rows it did not see, so a
 * closed branch leaves the list. `nova_poshta_loads` has one row per FINISHED load - the freshness of the
 * directory is read from it and from nothing else, so a load that died halfway leaves no mark.
 *
 * Orders keep the city and the branch as text, not as keys to these tables (the order must outlive the
 * directory), so deleting a row here touches no order.
 *
 * Self-contained, reads no class of the application (P-98).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nova_poshta_loads', function (Blueprint $table) {
            $table->id();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('cities')->default(0);
            $table->unsignedInteger('branches')->default(0);
        });

        Schema::create('nova_poshta_cities', function (Blueprint $table) {
            $table->id();
            $table->char('ref', 36)->unique('nova_poshta_cities_ref_unique');
            $table->string('name', 255);
            $table->string('area', 255)->nullable();
            $table->unsignedBigInteger('load_id');
            $table->timestamps();

            $table->index('name', 'nova_poshta_cities_name_index');
        });

        Schema::create('nova_poshta_branches', function (Blueprint $table) {
            $table->id();
            $table->char('ref', 36)->unique('nova_poshta_branches_ref_unique');
            $table->char('city_ref', 36);
            $table->unsignedInteger('number')->default(0);
            $table->string('name', 255);
            $table->string('address', 255)->nullable();
            $table->unsignedBigInteger('load_id');
            $table->timestamps();

            $table->foreign('city_ref', 'nova_poshta_branches_city_ref_foreign')->references('ref')->on('nova_poshta_cities')->cascadeOnDelete();
            $table->index(['city_ref', 'number'], 'nova_poshta_branches_city_number_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nova_poshta_branches');
        Schema::dropIfExists('nova_poshta_cities');
        Schema::dropIfExists('nova_poshta_loads');
    }
};
