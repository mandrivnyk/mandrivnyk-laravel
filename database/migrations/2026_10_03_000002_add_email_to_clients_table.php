<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P-94 (docs/tasks/P-94-client-emails.md): the clients table gets the e-mail
 * legacy kept in `wa_contact_emails`, a table the first measurement never
 * looked at.
 *
 * One nullable `varchar(255)` (CLAUDE.md width convention), and nothing else:
 * no unique index, because a shared family address must not break the import
 * on its first row (`phone_key` is not unique for the same reason); no
 * renames, no other column touched. A client without an address stays NULL,
 * never an empty string.
 *
 * down(): drops the column, so only addresses imported after this card are
 * lost. Guarded, because MariaDB DDL is not transactional.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('clients', 'email')) {
            return;
        }
        Schema::table('clients', fn (Blueprint $table) => $table->string('email')->nullable()->after('phone_key'));
    }

    public function down(): void
    {
        if (! Schema::hasColumn('clients', 'email')) {
            return;
        }
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('email'));
    }
};
