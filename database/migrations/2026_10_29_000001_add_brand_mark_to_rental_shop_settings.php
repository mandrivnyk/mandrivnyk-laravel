<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-548: the mark in the header, replaceable by the owner (legacy kept it in the theme settings too).
     *
     * The column holds a PATH: a leading slash means a file shipped in `public/` (the copy of the live site's mark),
     * anything else is a file on the `public` disk uploaded from the settings screen. NULL means "our vector"
     * (`public/images/logo.svg`). The row that exists now takes the live site's mark, which is the point of the card;
     * a row created later takes it from the model's defaults.
     */
    public function up(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->string('brand_mark')->nullable();
        });

        DB::table('rental_shop_settings')->update(['brand_mark' => '/images/mandrivnyk-mark.png']);
    }

    public function down(): void
    {
        Schema::table('rental_shop_settings', function (Blueprint $table) {
            $table->dropColumn('brand_mark');
        });
    }
};
