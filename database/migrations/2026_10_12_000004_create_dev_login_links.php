<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-247: one-time admin login links, dev only (the route that accepts them is not registered elsewhere).
 *
 * `token_hash` is the sha256 of the token, never the token. `used_at`, `user_id`, `used_ip` are the
 * trace of an entry: when, whom, from which address. The foreign key restricts: a user is never deleted
 * (ADR 0031 item 7), and the trace must not vanish with one.
 *
 * down(): drops the table; issued links and the trace of entries are forgotten, nothing else is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dev_login_links')) {
            return;
        }

        Schema::create('dev_login_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();
            $table->string('used_ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dev_login_links');
    }
};
