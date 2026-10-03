<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/tasks/P-93-shop-settings.md: the five general settings of the
     * rental shop that lived only in legacy (`wa_app_settings`, app `shop`,
     * measured 2026-10-03, docs/migration/09-settings.md). Single-row table,
     * like `rental_settings`, which carries the price rules and is not touched.
     *
     * Working hours are two states and both are kept: `hours_mode` is `always`
     * (round the clock) or `days`; the days and the range survive a switch to
     * `always`, so switching back does not lose them. Days are ISO weekdays
     * 1 (Mon) to 7 (Sun), as legacy stored them. Codes are varchar(16), no enum.
     *
     * The order number format is stored as legacy wrote it, with the Smarty
     * placeholder `{$order.id}`; the number itself stays a number in `orders`.
     *
     * The row is inserted here with the legacy values as the starting ones.
     */
    public function up(): void
    {
        Schema::create('rental_shop_settings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 64);
            $table->string('sender_email');
            $table->string('hours_mode', 16);
            $table->json('hours_days');
            $table->string('hours_from', 5);
            $table->string('hours_to', 5);
            $table->string('order_number_format', 64);
            $table->timestamps();
        });

        DB::table('rental_shop_settings')->insert([
            'name' => 'Туристический прокат Mandrivnyk',
            'phone' => 'тел. 093 662 49 36',
            'sender_email' => 'shop@mandrivnyk.kiev.ua',
            'hours_mode' => 'days',
            'hours_days' => json_encode([1, 2, 3, 4, 5]),
            'hours_from' => '10:00',
            'hours_to' => '19:00',
            'order_number_format' => '#100{$order.id}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_shop_settings');
    }
};
