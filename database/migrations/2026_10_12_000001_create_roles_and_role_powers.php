<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P-248 / ADR 0031: a role becomes a row, and the user points at it.
 *
 * `roles.code` is the key and equals what `users.role` already holds, so the two existing roles
 * need no conversion of users: 'full_access' (built-in: all powers by definition, no rows in
 * `role_powers`) and 'catalogue_only' (one power, `catalogue`). `users.role` gains a foreign key
 * to it, RESTRICT on delete: a role in use cannot disappear under its users.
 *
 * The migration reads no live code: names, codes and the one power are written here as strings.
 * Whether a user's access changes is checked, not hoped: every existing `users.role` must find
 * its row, or the migration stops before the key is added.
 *
 * down(): drops the key and both tables; `users.role` keeps its values. Every step is guarded
 * (MariaDB DDL is not transactional).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table) {
                $table->string('code', 16)->primary();
                $table->string('name', 100);
                $table->boolean('is_builtin')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('role_powers')) {
            Schema::create('role_powers', function (Blueprint $table) {
                $table->string('role', 16);
                $table->string('power', 16);
                $table->primary(['role', 'power']);
                $table->foreign('role')->references('code')->on('roles')->cascadeOnDelete()->cascadeOnUpdate();
            });
        }

        $now = now();
        DB::table('roles')->insertOrIgnore([
            ['code' => 'full_access', 'name' => 'Повний доступ', 'is_builtin' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'catalogue_only', 'name' => 'Лише каталог', 'is_builtin' => false, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('role_powers')->insertOrIgnore([['role' => 'catalogue_only', 'power' => 'catalogue']]);

        $orphans = DB::table('users')->whereNotNull('role')->whereNotIn('role', DB::table('roles')->select('code'))->count();
        if ($orphans > 0) {
            throw new RuntimeException("{$orphans} user(s) hold a role that has no row in `roles`; refusing to add the foreign key.");
        }

        if (! $this->userRoleKeyExists()) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreign('role')->references('code')->on('roles')->restrictOnDelete()->cascadeOnUpdate();
            });
        }
    }

    public function down(): void
    {
        if ($this->userRoleKeyExists()) {
            Schema::table('users', fn (Blueprint $table) => $table->dropForeign(['role']));
        }
        Schema::dropIfExists('role_powers');
        Schema::dropIfExists('roles');
    }

    private function userRoleKeyExists(): bool
    {
        return collect(Schema::getForeignKeys('users'))->contains(fn ($key) => $key['columns'] === ['role']);
    }
};
