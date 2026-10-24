<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-439: the ledger of telling (P-382) also keeps the letters a visitor's action sends to an ACCOUNT (a new password,
 * a confirmation, "you already have an account"), so a letter that could not be sent leaves a row in the one
 * vocabulary there is (`failed`, the class of the exception, never its message) and not a second table.
 * A row of that kind has no order: `order_id` may be empty and `customer_account_id` says whose letter it was.
 * `order_id` keeps its key to 'orders' (the rollback chain of the order tables is built from the files that name them).
 * The unique key (order, moment, recipient) is untouched; rows without an order never meet it (NULLs differ).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('order_notices', 'customer_account_id')) {
            return;
        }

        Schema::table('order_notices', function (Blueprint $table) {
            $table->foreignId('order_id')->nullable()->change();
            $table->foreignId('customer_account_id')->nullable()->after('order_id')->constrained('customer_accounts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('order_notices', 'customer_account_id')) {
            return;
        }

        DB::table('order_notices')->whereNull('order_id')->delete();

        Schema::table('order_notices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_account_id');
            $table->foreignId('order_id')->nullable(false)->change();
        });
    }
};
