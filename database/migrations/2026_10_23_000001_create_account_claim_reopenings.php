<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-432: the way back, and the trace of it. Two things were final before: a number shut for an account (three wrong facts,
 * or the account had already named three numbers) and a claim taken back by a manager. There is no SMS (ADR 0036), so the
 * manager is the only remedy, and every use of that remedy is one row here: WHO (`user_id`), WHEN, for WHICH account and
 * number, and WHAT kind of opening it was.
 *
 *  kind `number`: the manager opened a shut number for the account. `after_attempt_id` is the highest id in
 *    `account_claim_attempts` for that account and number at that moment; the wrong facts counted towards the lock of
 *    P-430 are those with a greater id, so the attempts themselves are never touched or deleted and the trace of the
 *    guesses stays whole. The number of the limit (3) is the same one, which is why opening is manual, one number at a time.
 *  kind `claim`: the manager put back a claim he had taken back. `account_claim_id` says which, and `was_revoked_at` /
 *    `was_revoked_by_id` keep who took it back and when, because putting it back clears those two columns of the claim.
 *
 * `account_claims.revoked_clients` (JSON) keeps the `clients.id` whose links the undo removed, so putting the claim back
 * restores exactly them. It is NULL on a claim taken back before this migration; the code then re-derives the rows by the
 * rule and refuses unless the result agrees with what the claim recorded as given.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_claim_reopenings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_account_id')->constrained('customer_accounts')->restrictOnDelete();
            $table->string('phone_key', 9);
            $table->string('kind', 16);
            $table->unsignedBigInteger('after_attempt_id')->nullable();
            $table->foreignId('account_claim_id')->nullable()->constrained('account_claims')->restrictOnDelete();
            $table->timestamp('was_revoked_at')->nullable();
            $table->foreignId('was_revoked_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['customer_account_id', 'phone_key']);
        });

        Schema::table('account_claims', function (Blueprint $table) {
            $table->json('revoked_clients')->nullable()->after('revoked_by_id');
        });
    }

    public function down(): void
    {
        Schema::table('account_claims', function (Blueprint $table) {
            $table->dropColumn('revoked_clients');
        });
        Schema::dropIfExists('account_claim_reopenings');
    }
};
