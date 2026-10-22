<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-431: the manager's decision on a claim that waits for a person (the classes whose disposition is `manager`). One
 * decision per claim: `resolution` is `handed` or `refused`, `resolved_by_id` / `resolved_at` say who and when,
 * `resolution_reason` is why (required by the code, kept here), and `resolved_clients` is the list of `clients.id` the manager
 * handed over (JSON), so the trace says WHAT was given and not only that something was. A handed row is a link in
 * `customer_account_client` with this claim's `claim_id`, exactly as the automatic hand-over makes it (P-426), so the
 * existing undo removes it with the rest. The reason is for the staff; the buyer is told only the state.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_claims', function (Blueprint $table) {
            $table->string('resolution', 16)->nullable()->after('revoked_by_id');
            $table->text('resolution_reason')->nullable()->after('resolution');
            $table->json('resolved_clients')->nullable()->after('resolution_reason');
            $table->timestamp('resolved_at')->nullable()->after('resolved_clients');
            $table->foreignId('resolved_by_id')->nullable()->after('resolved_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('account_claims', function (Blueprint $table) {
            $table->dropConstrainedForeignId('resolved_by_id');
            $table->dropColumn(['resolution', 'resolution_reason', 'resolved_clients', 'resolved_at']);
        });
    }
};
