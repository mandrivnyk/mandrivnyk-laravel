<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-672 (ADR 0041): `users.locale` - the interface language a member of staff chose for the panel.
 *
 * P-97 made the admin speak one language, Ukrainian, with no switch at all; ADR 0041 revises that
 * and gives the staff three (uk, en, de). The choice belongs to the person, not to the request, so
 * it lives on the row and survives logging out.
 *
 * `varchar(5)` by the convention for short code columns (P-35, the width of a locale), NOT NULL with
 * the default `uk`: a user who never opens the switch gets the language the panel had before this
 * card, and «no choice» needs no second spelling. Which codes are allowed is NOT a constraint here -
 * the set is `config('locales.admin')` and it is checked where it is read, because a column cannot
 * be changed as cheaply as a list.
 *
 * Self-contained, reads no application code (P-99): the word `uk` is written here, not fetched from
 * the config, so this migration gives the same result on a fresh database in a year.
 *
 * down(): drops the column. Nothing is lost that a person cannot pick again in one click.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'locale')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('locale', 5)->default('uk')->after('role');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'locale')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('locale');
        });
    }
};
