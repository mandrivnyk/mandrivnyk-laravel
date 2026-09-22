<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Парк" (ADR 0011).
     *
     * `legacy_id` is kept as documented even though the schema note "Що має
     * відтворити ETL" says fleet units are never migrated from legacy —
     * the column exists for a future manual reconciliation against the
     * manager's operational spreadsheet (docs/migration/04-rental-operations.md),
     * not for an automated ETL pass.
     */
    public function up(): void
    {
        Schema::create('fleet_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_product_id')->constrained('rental_products');
            $table->string('inventory_no')->unique();
            $table->string('size');
            $table->string('condition_note')->nullable();
            $table->foreignId('current_location_id')->constrained('locations');
            $table->string('status');
            $table->date('acquired_at');
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();

            $table->index('legacy_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fleet_units');
    }
};
