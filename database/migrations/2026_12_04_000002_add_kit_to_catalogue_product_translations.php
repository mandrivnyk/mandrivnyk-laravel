<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-655: what a rented thing COMES WITH, as a field of its own, per language.
 *
 * Until now there was nowhere to put it, so the owner typed it into `description`: product 32 holds
 * «2 дуги у чохлі, 18 кілочків у чохлі, верхній тент…» there, while product 80 holds 1 173 characters
 * of real prose in the same column. One column, two meanings, and nothing but the eye to tell them
 * apart - the owner's decision of 04.12 is to split them, and he refused the other road (guessing which
 * is which from the shape of the text) in the same review.
 *
 * It is NOT `extra_info`. That column (`2026_09_23_000001`, legacy `prokat_extra_info`) is the legacy's
 * own reference line - «Тент: 3000 мм; Кількість місць: 3+1; …» - it is written by the import and
 * reconciled against legacy 1:1, so the owner cannot keep a word of his own in it.
 *
 * Nullable with no default, and nothing fills it here: the owner curates it product by product
 * (`ProductKitSeeder` carries the one he asked for as the demonstrator). A product without one shows
 * no tab at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogue_product_translations', function (Blueprint $table) {
            if (! Schema::hasColumn('catalogue_product_translations', 'kit')) {
                $table->text('kit')->nullable()->after('description');
            }
        });
    }

    public function down(): void
    {
        Schema::table('catalogue_product_translations', function (Blueprint $table) {
            if (Schema::hasColumn('catalogue_product_translations', 'kit')) {
                $table->dropColumn('kit');
            }
        });
    }
};
