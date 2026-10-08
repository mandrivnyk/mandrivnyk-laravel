<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-159: `users.order_card_blocks`, the order of the six blocks of the order
 * card for one user: their keys joined by commas.
 *
 * A second named value next to `order_card_width` (P-158), not a bag. NOT NULL
 * with the default written here as a string, the order the owner named in
 * P-158 (not read from the application: a migration is a record of what
 * happened). A user who never dragged anything reads that order, and no
 * existing row needs filling. varchar(64): a list of six words, 45 characters
 * in the default order; the 16 of the convention is for single codes.
 *
 * down(): drops the column; the chosen order is forgotten, nothing else is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'order_card_blocks')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('order_card_blocks', 64)->default('order,client,items,deposit,delivery,events')->after('order_card_width');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'order_card_blocks')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('order_card_blocks'));
        }
    }
};
