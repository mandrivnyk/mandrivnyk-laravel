<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-283: `users.order_item_columns`, the order of the eight movable columns of the "Позиції"
 * block of the order card for one user: their keys joined by commas. The column with the
 * thumbnail is not in the list: it does not move.
 *
 * The same shape as `order_card_blocks` (P-159): a named value next to it, NOT NULL, the default
 * written here as a string (not read from the application: a migration is a record of what
 * happened), so no existing row needs filling. varchar(64): eight words, 51 characters in the
 * default order.
 *
 * down(): drops the column; the chosen order is forgotten, nothing else is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'order_item_columns')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('order_item_columns', 64)->default('name,quantity,price,sum,term,weekend,prepay,deposit')->after('order_card_blocks');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'order_item_columns')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('order_item_columns'));
        }
    }
};
