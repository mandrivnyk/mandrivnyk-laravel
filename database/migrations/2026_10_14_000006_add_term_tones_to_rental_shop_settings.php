<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-287: two choices of the owner about the term in the "Позиції" block of an order.
     *
     * - `term_tones` (boolean): whether different terms are painted in different colours (P-267). On, as it was before this card.
     * - `term_repeat` (varchar(16), no enum): `each` (the term stands in every line, as before this card) or `once`
     *   (a term that is one for all the lines stands once, in the row of the group, and the column "Строк" is gone).
     *
     * Existing rows take the defaults, so nothing on any screen changes until the owner chooses. This migration reads
     * no class of the application: the words are written here.
     */
    public function up(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->boolean('term_tones')->default(true);
            $table->string('term_repeat', 16)->default('each');
        });
    }

    public function down(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->dropColumn(['term_tones', 'term_repeat']);
        });
    }
};
