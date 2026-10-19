<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-382: the state of telling, as a fact of its own and not as the text of a comment. One row per order, moment
 * and recipient, written as `pending` in the same transaction as the order and settled after the response.
 * A row that stays `pending` is the process that died before the telling; no row at all is an order from before
 * P-376, to which the state does not apply. Nothing is backfilled: the migrated orders get no rows.
 * Codes are `varchar(16)` (P-35); `failure` holds the class of the exception, never its message.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_notices')) {
            return;
        }

        Schema::create('order_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('moment', 16);
            $table->string('recipient', 16);
            $table->string('state', 16);
            $table->string('channel', 16)->nullable();
            $table->string('failure', 120)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('settled_at')->nullable();

            $table->unique(['order_id', 'moment', 'recipient']);
            $table->index('state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_notices');
    }
};
