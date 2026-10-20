<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-393: the one switch of the weekend promo for the whole shop, and nothing else.
     *
     * `2026_10_20_000002_drop_the_weekend_columns_from_rental_settings` dropped `weekend_enabled`
     * together with the four columns of the rule. That migration was right about the four: the
     * owner never changed the days or the billed days, so they stay constants. It was wrong about
     * this one, and the fault was in the QUESTION, not in the migration: "did you ever change the
     * rule" was taken for "will you never want the promo off". Those are two statements, and the
     * owner answered the second one "yes, I may" afterwards.
     *
     * The column comes back in `rental_shop_settings`, not in `rental_settings`: that is the row
     * the settings screen edits and the journal writes, so a column here has a field and a journal
     * line from the day it exists. A column nobody can set is how P-392 began. Default on, as
     * production runs (`weekend_enabled = 1`, measured 2026-10-19..20); existing rows take it, so
     * nothing changes until the owner turns it off. The four other columns are NOT restored.
     */
    public function up(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->boolean('weekend_enabled')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->dropColumn('weekend_enabled');
        });
    }
};
