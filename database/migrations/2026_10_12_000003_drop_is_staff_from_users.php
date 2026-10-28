<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-249 / ADR 0031: the panel pass stops being a flag. `users.is_staff` is removed; whoever holds
 * a role with at least one power is let in.
 *
 * Access must not move, so up() first checks that the two answers already agree for every user:
 * "has the flag" and "has a role with powers" (the built-in role, or one with rows in
 * `role_powers`). A user for whom they differ would be locked out or let in by this migration;
 * it stops with their count instead of deciding for a person. Nothing is read from live code:
 * the test is the two tables, in SQL.
 *
 * down(): puts the column back (after `password`, default false) and sets it for every user whose
 * role holds powers, so the old gate gives the same answer as the new one did.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'is_staff')) {
            return;
        }

        $locked = $this->usersWithPowers(false)->where('is_staff', true)->count();
        $opened = $this->usersWithPowers(true)->where('is_staff', false)->count();
        if ($locked > 0 || $opened > 0) {
            throw new RuntimeException("Access would change: {$locked} user(s) with the panel flag have no role with powers, {$opened} without the flag have one. Settle them first; refusing to drop `users.is_staff`.");
        }

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_staff'));
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'is_staff')) {
            return;
        }

        Schema::table('users', fn (Blueprint $table) => $table->boolean('is_staff')->default(false)->after('password'));

        $this->usersWithPowers(true)->update(['is_staff' => true]);
    }

    /** Users whose role does (true) or does not (false) hold at least one power, by the tables alone. */
    private function usersWithPowers(bool $holds): Builder
    {
        $has = fn ($q) => $q
            ->whereIn('role', DB::table('roles')->where('is_builtin', true)->select('code'))
            ->orWhereIn('role', DB::table('role_powers')->select('role'));

        return DB::table('users')->where(
            $holds ? $has : fn ($q) => $q->whereNull('role')->orWhere(fn ($n) => $n->whereNotNull('role')
                ->whereNotIn('role', DB::table('roles')->where('is_builtin', true)->select('code'))
                ->whereNotIn('role', DB::table('role_powers')->select('role'))),
        );
    }
};
