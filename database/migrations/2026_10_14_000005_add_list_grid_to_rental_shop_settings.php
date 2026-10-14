<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-286: which lines the lists of the admin draw, chosen by the owner, one choice for every list.
     *
     * `list_grid` (varchar(16), no enum): `rows` (the lines between rows, the way every list was drawn before this
     * card), `both` (rows and columns), `cols` (columns only) or `none`. Existing rows take `rows`, so nothing on any
     * screen changes until the owner chooses. This migration reads no class of the application: the word is written here.
     */
    public function up(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->string('list_grid', 16)->default('rows');
        });
    }

    public function down(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->dropColumn('list_grid');
        });
    }
};
