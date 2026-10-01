<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * docs/architecture/order-schema.md, "order_events" (ADR 0013, P-50).
     *
     * The only way an order changes state. `actor_id` is nullable (an action
     * without a person is written without an actor); `from_status` is
     * nullable (the first event has no previous state, no synthetic
     * "created" state). No `legacy_id` and no timestamps: the document lists
     * neither.
     */
    public function up(): void
    {
        Schema::create('order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->timestamp('occurred_at');
            $table->string('note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_events');
    }
};
