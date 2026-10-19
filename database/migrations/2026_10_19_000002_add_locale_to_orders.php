<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-376: the language of the order, so that the letter to the buyer is written in it (ADR 0009: both
 * languages are equal; legacy tied the letter to the Ukrainian storefront and a buyer on the Russian
 * one got nothing). `varchar(5)` is the width of every locale column (P-35).
 *
 * Nullable: the 1 707 migrated orders and the orders a manager takes by phone have no language to
 * record, and nothing is backfilled. A pure addition, so `down()` loses only languages recorded after
 * this card. Guarded so a re-run after a half-applied attempt is harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('orders', 'locale')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->string('locale', 5)->nullable()->after('channel');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('orders', 'locale')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('locale');
        });
    }
};
