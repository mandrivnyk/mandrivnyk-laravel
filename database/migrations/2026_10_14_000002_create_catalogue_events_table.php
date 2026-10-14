<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-279: the journal of the catalogue. One row is one thing a person did to a product or a category
 * in the admin: created it, deleted it, or changed one field (`label` is the field in the words of
 * the screen, `old_value` and `new_value` the values in words).
 *
 * The import writes nothing here: the journal is about an action of a person, not a write into
 * the table (198 products would drown the one line that matters).
 *
 * `subject` is a short code (`product`, `category`), `varchar(16)`, no `enum` (P-35); `subject_id`
 * has NO foreign key on purpose: the row of a deleted product must outlive the product ("видалено"
 * is itself a line), so `subject_label` keeps what it was called. `actor_id` is null when nobody
 * was logged in (ADR 0013). No history is carried over: before this table nobody wrote one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('catalogue_events')) {
            return;
        }

        Schema::create('catalogue_events', function (Blueprint $table) {
            $table->id();
            $table->string('subject', 16);
            $table->unsignedBigInteger('subject_id');
            $table->string('subject_label')->nullable();
            $table->string('type', 16);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('field', 64)->nullable();
            $table->string('label')->nullable();
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['subject', 'subject_id', 'occurred_at']);
            $table->index(['subject', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_events');
    }
};
