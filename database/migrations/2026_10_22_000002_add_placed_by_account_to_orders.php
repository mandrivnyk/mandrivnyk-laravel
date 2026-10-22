<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-428 / ADR 0036 ("an order on someone else's number", 2026-10-22): an order remembers WHICH ACCOUNT placed it.
 * A client row describes the renter, so an order typed for a friend must not lock the friend's row onto the
 * buyer; instead the order itself says who made it, and the cabinet reads both ways. NULL: a guest, and every
 * order that existed before accounts did. Nothing is back-filled: no order of ours was placed by an account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('placed_by_account_id')->nullable()->after('customer_id')
                ->constrained('customer_accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('placed_by_account_id');
        });
    }
};
