<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-430 / ADR 0036: the trace of the attempts to claim a number that did NOT end in an act. An act of `account_claims`
 * is written when something is given or kept for a manager; an attempt that was refused (the fact named did not match
 * the history on the number, the account had already named too many numbers, the number had already been tried wrongly
 * too often) writes nothing there, and without this table the manager would see an abuse only after somebody complained.
 *
 * One row is one refused attempt: WHO (the account), WHICH number (`phone_key`, the last nine digits), WHAT came of it
 * (`outcome`: wrong_fact | locked | over_limit) and WHEN. The values the claimant typed are NOT kept: they are guesses
 * about somebody else's orders and the manager needs the count and the number, not the guess. Never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_claim_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_account_id')->constrained('customer_accounts')->restrictOnDelete();
            $table->string('phone_key', 9);
            $table->string('outcome', 16);
            $table->timestamps();

            $table->index(['customer_account_id', 'phone_key']);
            $table->index('phone_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_claim_attempts');
    }
};
