<?php

use App\Modules\Customers\Etl\PhoneKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-426 / ADR 0036: the claim of old history by phone. One row is ONE ACT: this account named this number once, and
 * the rule of P-422 decided what the number gives. The row keeps what was decided (class, disposition, rows and orders
 * given and withheld) and what the claimant said (the name asked for by the "second" classes), so the manager sees
 * an act, not a bare link, and can undo it: `revoked_at` / `revoked_by_id` say that it was undone, by whom and when.
 * The row is never deleted: a silent undo is no better than a silent claim.
 *
 * UNIQUE (account, number): a number is named once per account. A second run of the same number is not evaluated again
 * and gives nothing new (card, point 6); a revoked claim stays, so the same account cannot take the number back by
 * naming it again. `phone_key` is the last nine digits ({@see PhoneKey}), the number the
 * claimant typed about himself.
 *
 * `class` is varchar(24), not the 16 of the convention: the longest code of PhoneGroupClass is 19 characters
 * (`same_person_variant`). NULL there means a number carried by ONE client row (no group, so no class).
 *
 * `customer_account_client.claim_id` says which act made a link, so that undoing the act removes exactly its links and
 * not those the checkout made (P-425). NULL: the checkout's link, which an undo never touches.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_account_id')->constrained('customer_accounts')->restrictOnDelete();
            $table->string('phone_key', 9);
            $table->string('class', 24)->nullable();
            $table->string('disposition', 16);
            $table->string('outcome', 16);
            $table->string('name_given')->nullable();
            $table->unsignedInteger('rows_given')->default(0);
            $table->unsignedInteger('rows_withheld')->default(0);
            $table->unsignedInteger('orders_given')->default(0);
            $table->unsignedInteger('orders_withheld')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['customer_account_id', 'phone_key']);
            $table->index('phone_key');
        });

        Schema::table('customer_account_client', function (Blueprint $table) {
            $table->foreignId('claim_id')->nullable()->after('client_id')->constrained('account_claims')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_account_client', function (Blueprint $table) {
            $table->dropConstrainedForeignId('claim_id');
        });
        Schema::dropIfExists('account_claims');
    }
};
