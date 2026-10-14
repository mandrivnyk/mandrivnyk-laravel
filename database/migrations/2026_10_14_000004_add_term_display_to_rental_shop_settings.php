<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-285: how a term is written for a person, chosen by the owner and not by the code.
     *
     * - `term_format` (varchar(16), no enum): one of a closed list of spellings; the default is the one in force
     *   before this card, `year_once` (`20.08 — 29.08.2026`).
     * - `term_days_place` (varchar(16)): where the length "(9 днів)" stands, `under` (second line) or `inline`.
     *
     * Existing rows take the defaults, so nothing on any screen changes until the owner chooses. This migration
     * reads no class of the application: the words are written here.
     */
    public function up(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->string('term_format', 16)->default('year_once');
            $table->string('term_days_place', 16)->default('under');
        });
    }

    public function down(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->dropColumn(['term_format', 'term_days_place']);
        });
    }
};
