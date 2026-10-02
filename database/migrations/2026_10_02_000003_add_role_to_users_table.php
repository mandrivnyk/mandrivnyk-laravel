<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-67 / ADR 0028: `users.role`, varchar(16), no DB enum.
 *
 * The column stays NULLABLE on purpose: "a user without a role has no access
 * to clients and orders" is the rule, and NULL is how it is stored. A default
 * would hand out a role to everyone created later.
 *
 * The risk of the card is the owner losing what he sees today, so the
 * existing staff users are given `full_access` explicitly and the result is
 * verified; nothing relies on a default. `is_staff` is untouched.
 *
 * down(): drops the column. Roles are lost, `is_staff` is not; re-running up()
 * restores full access for every staff user, so a round trip is harmless for
 * the data that exists at the time of this card. Each step is guarded
 * (MariaDB DDL is not transactional).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'role')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('role', 16)->nullable()->after('is_staff');
            });
        }

        DB::table('users')->where('is_staff', true)->whereNull('role')->update(['role' => 'full_access']);

        $missing = DB::table('users')->where('is_staff', true)->where(fn ($q) => $q->whereNull('role')->orWhere('role', '!=', 'full_access'))->count();
        if ($missing > 0) {
            throw new RuntimeException("{$missing} staff user(s) did not receive the full_access role; refusing to continue.");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'role')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('role'));
        }
    }
};
