<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-278: the journal of a client. One row is one corrected field of one person (name or phone):
 * who corrected it, when, from what to what, and from which order. The old value is the point of
 * the row; the derived `phone_key` is not a field a person types and is not here.
 *
 * `field` is a short code (`name`, `phone`), `varchar(16)`, no `enum` (P-35). `client_id` restricts:
 * a client with a history is not deleted quietly. `actor_id` is null when nobody was logged in
 * (ADR 0013). `order_id` is the order the correction was made from; the order is not deleted in
 * practice, but if it is, the row stays and loses only the pointer (`nullOnDelete`).
 * `old_value` and `new_value` follow the width of `clients.name` / `clients.phone` (255) and are
 * nullable because a client may have had no name or phone.
 *
 * No history is carried over: before this table nobody wrote one, and the earlier corrections
 * are unknown.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('client_events')) {
            return;
        }

        Schema::create('client_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('field', 16);
            $table->string('old_value')->nullable();
            $table->string('new_value')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['client_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_events');
    }
};
