<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-449: one row that requests queue on while they take an order number. The number is "largest + 1" and must be read
 * under a lock; locking the range of `orders` for that deadlocked (1213) as soon as two requests came together, because
 * both held the gap above the last number and both then wanted to insert into it. A single row has no gap: the second
 * request waits for the first one's commit and goes on. The row carries no data; the unique index on `orders.number`
 * stays the last guard against two equal numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_number_lock')) {
            return;
        }

        Schema::create('order_number_lock', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
        });

        DB::table('order_number_lock')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('order_number_lock');
    }
};
