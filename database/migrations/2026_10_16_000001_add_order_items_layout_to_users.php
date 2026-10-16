<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-289: `users.order_items_layout`, varchar(16): 'table' or 'tiles' - how the "Позиції" block of the order card is
 * drawn for one user.
 *
 * A named value of one user, next to `order_item_columns` (P-283), not a bag of settings. NOT NULL with the default
 * 'table': a user who never pressed the switch reads the table the card always had, and no existing row needs filling.
 * The two words are written here as strings, not read from the application (a migration is a record of what happened).
 *
 * down(): drops the column; the chosen layout is forgotten, nothing else is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'order_items_layout')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('order_items_layout', 16)->default('table')->after('order_item_columns');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'order_items_layout')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('order_items_layout'));
        }
    }
};
