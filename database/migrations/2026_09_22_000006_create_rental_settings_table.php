<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/rental-schema.md, "Тариф": single-row defaults
     * table. No `legacy_id`: the document does not list one, and there is
     * no per-row legacy source — these values come from the legacy plugin's
     * global settings, not a legacy table row.
     */
    public function up(): void
    {
        Schema::create('rental_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('weekend_enabled');
            $table->unsignedTinyInteger('weekend_pickup_weekday');
            $table->unsignedTinyInteger('weekend_return_weekday');
            $table->unsignedTinyInteger('weekend_billed_days');
            $table->unsignedTinyInteger('weekend_tier_day');
            $table->unsignedInteger('min_rental_days');
            $table->unsignedInteger('min_lead_days');
            $table->unsignedInteger('max_advance_days');
            $table->json('blocked_dates')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_settings');
    }
};
