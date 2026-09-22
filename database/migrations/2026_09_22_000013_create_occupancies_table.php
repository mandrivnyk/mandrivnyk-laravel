<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Зайнятість" (ADR 0011): the
     * central entity of the module. `fleet_unit_id` is nullable until
     * issue, `booking_id` is nullable for servicing rows that have no
     * booking at all. `actual_from`/`actual_to` are nullable until filled
     * in by events; `planned_from`/`planned_to` are always known ahead of
     * time. The index matches exactly the columns the availability query
     * needs, per the document.
     */
    public function up(): void
    {
        Schema::create('occupancies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rental_product_id')->constrained('rental_products');
            $table->foreignId('fleet_unit_id')->nullable()->constrained('fleet_units')->nullOnDelete();
            $table->foreignId('location_id')->constrained('locations');
            $table->string('cause');
            $table->foreignId('booking_id')->nullable()->constrained('rental_bookings')->nullOnDelete();
            $table->date('planned_from');
            $table->date('planned_to');
            $table->timestamp('actual_from')->nullable();
            $table->timestamp('actual_to')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(
                ['rental_product_id', 'location_id', 'planned_from', 'planned_to'],
                'occupancies_availability_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('occupancies');
    }
};
