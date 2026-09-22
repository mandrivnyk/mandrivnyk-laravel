<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Парк" (ADR 0013): "Дія без
     * людини пишеться без актора" — `actor_id` is nullable, referencing
     * `users`. No `legacy_id`: the document does not list one, and legacy
     * has no per-unit event log at all (docs/migration/05-occupancy-period.md, Q7).
     */
    public function up(): void
    {
        Schema::create('fleet_unit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fleet_unit_id')->constrained('fleet_units')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('location_id')->constrained('locations');
            $table->string('type');
            $table->timestamp('occurred_at');
            $table->string('from_status');
            $table->string('to_status');
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fleet_unit_events');
    }
};
