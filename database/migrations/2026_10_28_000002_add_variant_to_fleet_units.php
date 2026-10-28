<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-538: a unit of the park names the catalogue variant it is - a reference, not a text. Colour, size, version and any
 * future trait already live in the variant, so the park needs no field of its own for each of them.
 * Nullable: every unit that exists keeps the null it has; only a person fills it. `size` stays as a note of the register.
 * That the variant belongs to the unit's own product is enforced on the model (FleetUnit::booted), not by the schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fleet_units', function (Blueprint $table): void {
            $table->foreignId('catalogue_product_variant_id')->nullable()->after('size')
                ->constrained('catalogue_product_variants')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fleet_units', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('catalogue_product_variant_id');
        });
    }
};
