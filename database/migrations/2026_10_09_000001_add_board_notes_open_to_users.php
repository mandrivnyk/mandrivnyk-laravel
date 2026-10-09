<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-156: `users.board_notes_open`, whether this user keeps the occupancy board's two
 * caveat paragraphs unfolded.
 *
 * A named value of one user, not a bag of settings (same shape as `order_card_width`,
 * P-158). NOT NULL with the default false: a user who never unfolded them reads the
 * board with the caveats folded, and no existing row needs filling.
 *
 * down(): drops the column; the choice is forgotten, nothing else is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'board_notes_open')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('board_notes_open')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'board_notes_open')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('board_notes_open'));
        }
    }
};
