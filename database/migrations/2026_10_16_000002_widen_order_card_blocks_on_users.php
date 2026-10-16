<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-293: `users.order_card_blocks` carries the width of each block as well as the order: a word with a
 * number after a colon (`items:2,order,client,…`), a word without one is one column. The stored value
 * stays the ONE place the card's placement lives.
 *
 * varchar(64) -> varchar(128). The longest value the application writes (six words, each `:2`) is 54
 * characters, so 64 would still hold it; the room is for a hand-edited value and for a second digit, not
 * for a need. NOT NULL and the default are restated because `change()` rebuilds the column definition:
 * the default is written here as a string, the order the owner named in P-158 (a migration is a record of
 * what happened and reads no code of the application).
 *
 * down(): a value longer than 64 characters cannot be narrowed (strict mode refuses it), so such a value
 * is replaced by the default order first. Only a hand-written value is that long; the widths the card
 * writes fit in 54 and survive.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'order_card_blocks')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('order_card_blocks', 128)->default('order,client,items,deposit,delivery,events')->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'order_card_blocks')) {
            DB::table('users')->whereRaw('CHAR_LENGTH(order_card_blocks) > 64')->update(['order_card_blocks' => 'order,client,items,deposit,delivery,events']);
            Schema::table('users', function (Blueprint $table) {
                $table->string('order_card_blocks', 64)->default('order,client,items,deposit,delivery,events')->change();
            });
        }
    }
};
