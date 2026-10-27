<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-523: the journal of the supplier credentials. One row is one fact: the credentials of a profile were replaced
 * (which fields, by NAME) or erased. There is NO column that could hold a value of a credential: not the password,
 * not its length or hash, not the login, the address or `auth_extra`. `profile_code` is a name, not a foreign key:
 * the line outlives the profile. `actor_id` is null when nobody was logged in (ADR 0013).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_sync_supplier_events')) {
            return;
        }

        Schema::create('stock_sync_supplier_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('profile_code', 64);
            $table->string('type', 16);
            $table->timestamp('occurred_at');
            $table->text('note');
            $table->timestamps();

            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_sync_supplier_events');
    }
};
