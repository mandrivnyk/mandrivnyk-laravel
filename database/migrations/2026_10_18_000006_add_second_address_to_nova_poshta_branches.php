<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-366-the-whole-country-answers.md. The carrier gives the short address of a branch in two languages
 * (`ShortAddress`, `ShortAddressRu` - seen in the owner's one-request measurement of 2026-10-18, 54 fields in a row), and
 * the directory kept one. `address` stays the Ukrainian one; `address_ru` is the Russian one, nullable: a branch the carrier
 * gave none for keeps showing `address` (Directory counts such rows).
 *
 * No data is moved: a filled table gets the column empty until the next load.
 *
 * Self-contained, reads no class of the application (P-98).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nova_poshta_branches', function (Blueprint $table) {
            $table->string('address_ru', 255)->nullable()->after('address');
        });
    }

    public function down(): void
    {
        Schema::table('nova_poshta_branches', function (Blueprint $table) {
            $table->dropColumn('address_ru');
        });
    }
};
