<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-272 / ADR 0013: the journal of access. One row is one sentence ("Доступ надано: роль «Менеджер»")
 * saying what changed, who did it and when.
 *
 * What the row is ABOUT is two typed keys, not one polymorphic id: `user_id` (access given or taken
 * away from this person) and `role_code` (this role was made, changed, deleted). Exactly one is set.
 * `role_code` has NO foreign key on purpose: a role can be deleted (DeleteRole), and the journal
 * must outlive it; a key would either forbid the deletion or blank the column. It is the role's
 * code, `varchar(16)` like `roles.code`. `user_id` restricts: a user is never deleted.
 * `actor_id` is null when the shell of the server did it (`user:role`).
 *
 * No history is carried over: before this table nobody wrote one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('access_events')) {
            return;
        }

        Schema::create('access_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('role_code', 16)->nullable();
            $table->string('type', 16);
            $table->timestamp('occurred_at');
            $table->string('note', 500);
            $table->timestamps();

            $table->index(['user_id', 'occurred_at']);
            $table->index(['role_code', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_events');
    }
};
