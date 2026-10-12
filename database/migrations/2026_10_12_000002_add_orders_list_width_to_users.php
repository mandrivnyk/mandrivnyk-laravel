<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-241: `users.orders_list_width`, the width in pixels this user pulled the list of
 * `/admin/orders` to.
 *
 * A named value of one user, not a bag of settings (same shape as `order_card_width`, P-158).
 * Nullable on purpose: NULL means "never pulled", and the list keeps its default width
 * (a range, not a number), so no existing row needs filling and the default can still move.
 *
 * down(): drops the column; the pulled width is forgotten, nothing else is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'orders_list_width')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedSmallInteger('orders_list_width')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'orders_list_width')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('orders_list_width'));
        }
    }
};
