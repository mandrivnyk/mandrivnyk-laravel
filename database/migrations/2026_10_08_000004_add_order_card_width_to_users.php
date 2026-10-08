<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-158: `users.order_card_width`, varchar(16): 'narrow' or 'full'.
 *
 * A named value of one user, not a bag of settings. NOT NULL with the default
 * 'narrow': a user who never pressed the switch reads the narrow card, and no
 * existing row needs filling. The two words are written here as strings, not
 * read from the application (a migration is a record of what happened).
 *
 * down(): drops the column; the chosen width is forgotten, nothing else is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'order_card_width')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('order_card_width', 16)->default('narrow')->after('role');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'order_card_width')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('order_card_width'));
        }
    }
};
