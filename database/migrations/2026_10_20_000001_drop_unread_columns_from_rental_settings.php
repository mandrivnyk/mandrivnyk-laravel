<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-392-the-weekend-rule-is-right-by-coincidence.md: three columns nothing reads.
     * `min_lead_days` and `max_advance_days` are 0 (off) on production; `min_rental_days` is 1
     * there, and the code reads the column of the same name on the PRODUCT, not this one.
     *
     * The table stays: `blocked_dates` is data and `ClosedDates` reads it. The `weekend_*`
     * columns stay too (no card asked to drop them); the code no longer reads them either.
     *
     * Rolling back restores the columns with the production values as defaults (1, 0, 0).
     */
    public function up(): void
    {
        Schema::table('rental_settings', function (Blueprint $table) {
            $table->dropColumn(['min_rental_days', 'min_lead_days', 'max_advance_days']);
        });
    }

    public function down(): void
    {
        Schema::table('rental_settings', function (Blueprint $table) {
            $table->unsignedInteger('min_rental_days')->default(1)->after('weekend_tier_day');
            $table->unsignedInteger('min_lead_days')->default(0)->after('min_rental_days');
            $table->unsignedInteger('max_advance_days')->default(0)->after('min_lead_days');
        });
    }
};
