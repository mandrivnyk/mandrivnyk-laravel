<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-392-the-weekend-rule-is-right-by-coincidence.md, the owner's decision of
     * 2026-10-20: the weekend rule is a constant in the code, so these five columns are read by
     * nothing. They are the same case as the three dropped just before them, and the same
     * argument as P-388: a field that promises control and does not give it is worse than no
     * field. Nothing can be written here any more, which is the point.
     *
     * The table stays, with `blocked_dates` alone: closed days are DATA, they change, and
     * `ClosedDates` reads them.
     *
     * Rolling back restores the five with production's values as defaults (enabled, Friday to
     * Monday, two billed days, tier day two). The numbers are written out here on purpose: a
     * migration is a record of what happened and must not read live code, so it does not
     * reference `WeekendRule` even though they are the same values today.
     */
    public function up(): void
    {
        Schema::table('rental_settings', function (Blueprint $table) {
            $table->dropColumn([
                'weekend_enabled', 'weekend_pickup_weekday', 'weekend_return_weekday',
                'weekend_billed_days', 'weekend_tier_day',
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('rental_settings', function (Blueprint $table) {
            $table->boolean('weekend_enabled')->default(true)->after('id');
            $table->unsignedTinyInteger('weekend_pickup_weekday')->default(5)->after('weekend_enabled');
            $table->unsignedTinyInteger('weekend_return_weekday')->default(1)->after('weekend_pickup_weekday');
            $table->unsignedTinyInteger('weekend_billed_days')->default(2)->after('weekend_return_weekday');
            $table->unsignedTinyInteger('weekend_tier_day')->default(2)->after('weekend_billed_days');
        });
    }
};
