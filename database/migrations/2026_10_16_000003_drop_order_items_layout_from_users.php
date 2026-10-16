<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-294: takes `users.order_items_layout` away. The tiles view of the "Позиції" block (P-289) was removed - a feature
 * taken off, not a defect fixed - and with it the only reader and the only writer of the column.
 *
 * Forward, not an edit of 2026_10_16_000001: that file is the record of what happened and stays as it was.
 *
 * down(): puts the column back exactly as P-289 made it - varchar(16), NOT NULL, default 'table', after
 * `order_item_columns`. What users had chosen is not restored (the column is gone with its values); every row reads
 * 'table', which is also what a user who never pressed the switch had. The words are written here as strings, not read
 * from the application (a migration is a record of what happened).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'order_items_layout')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('order_items_layout'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'order_items_layout')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('order_items_layout', 16)->default('table')->after('order_item_columns');
            });
        }
    }
};
