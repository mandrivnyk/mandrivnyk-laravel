<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Бронювання" (ADR 0013):
     * `actor_id` nullable for system-driven transitions. No `legacy_id`:
     * not listed in the document, and this table is a new concept (legacy
     * has no per-booking status transition log).
     */
    public function up(): void
    {
        Schema::create('rental_booking_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained('rental_bookings')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('location_id')->constrained('locations');
            $table->string('from_status');
            $table->string('to_status');
            $table->timestamp('occurred_at');
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_booking_events');
    }
};
