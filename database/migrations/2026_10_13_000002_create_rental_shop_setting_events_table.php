<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-277: the journal of the rental settings. One row is one changed setting, said in words
 * ("Телефон: «050» → «067»"): who changed it and when. A save that changes nothing writes nothing.
 * `field` is the key of the setting on the screen (a name, not a foreign key: it is only a
 * handle for a reader, the sentence is the record). `actor_id` is null when nobody was logged in
 * (ADR 0013). No history is carried over: before this table nobody wrote one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rental_shop_setting_events')) {
            return;
        }

        Schema::create('rental_shop_setting_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('field', 32);
            $table->timestamp('occurred_at');
            $table->text('note');
            $table->timestamps();

            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_shop_setting_events');
    }
};
