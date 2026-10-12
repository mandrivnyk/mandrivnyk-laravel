<?php

namespace Tests\Feature\Users;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RollsBackMigrationFiles;
use Tests\TestCase;

/**
 * P-248: `down()` removes the tables and the key and leaves `users.role` with its values; `up()`
 * gives back the two rows and puts the key on again, and stops (rather than adding a key that
 * would fail) when a user holds a role with no row. No RefreshDatabase: DDL commits implicitly.
 */
class RolesMigrationRollbackTest extends TestCase
{
    use RollsBackMigrationFiles;

    private const MIGRATION = '2026_10_12_000001_create_roles_and_role_powers';

    protected function tearDown(): void
    {
        DB::table('users')->whereIn('email', ['p248-a@example.test', 'p248-b@example.test'])->delete();
        Artisan::call('migrate');

        parent::tearDown();
    }

    public function test_the_two_existing_roles_become_two_rows_and_users_keep_their_role(): void
    {
        Artisan::call('migrate');
        $this->assertSame(['catalogue_only', 'full_access'], DB::table('roles')->orderBy('code')->pluck('code')->all());
        $this->assertSame([1, 0], [(int) DB::table('roles')->where('code', 'full_access')->value('is_builtin'), (int) DB::table('roles')->where('code', 'catalogue_only')->value('is_builtin')]);
        $this->assertSame(['catalogue'], DB::table('role_powers')->where('role', 'catalogue_only')->pluck('power')->all());
        $this->assertSame(0, DB::table('role_powers')->where('role', 'full_access')->count());
        $this->assertSame('varchar(16)', collect(Schema::getColumns('role_powers'))->firstWhere('name', 'power')['type']);

        $this->rollBackMigrationFiles([self::MIGRATION]);

        $this->assertFalse(Schema::hasTable('roles'));
        $this->assertFalse(Schema::hasTable('role_powers'));
        $this->assertTrue(Schema::hasColumn('users', 'role'));
        DB::table('users')->insert([
            ['name' => 'a', 'email' => 'p248-a@example.test', 'password' => 'x', 'is_staff' => true, 'role' => 'full_access'],
            ['name' => 'b', 'email' => 'p248-b@example.test', 'password' => 'x', 'is_staff' => true, 'role' => 'catalogue_only'],
        ]);

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $this->assertSame('full_access', DB::table('users')->where('email', 'p248-a@example.test')->value('role'));
        $this->assertSame('catalogue_only', DB::table('users')->where('email', 'p248-b@example.test')->value('role'));
        $this->assertTrue(collect(Schema::getForeignKeys('users'))->contains(fn ($key) => $key['columns'] === ['role'] && $key['foreign_table'] === 'roles'));
    }

    public function test_it_refuses_to_add_the_key_when_a_user_holds_a_role_that_has_no_row(): void
    {
        Artisan::call('migrate');
        $this->rollBackMigrationFiles([self::MIGRATION]);
        DB::table('users')->insert(['name' => 'a', 'email' => 'p248-a@example.test', 'password' => 'x', 'is_staff' => true, 'role' => 'boss']);

        try {
            Artisan::call('migrate');
            $this->fail('the migration went through with a user whose role has no row');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no row in `roles`', $e->getMessage());
        }

        $this->assertFalse(collect(Schema::getForeignKeys('users'))->contains(fn ($key) => $key['columns'] === ['role']));
        DB::table('users')->where('email', 'p248-a@example.test')->delete();
    }

    public function test_the_migration_refers_to_no_class_of_the_application(): void
    {
        $code = '';
        foreach (token_get_all(file_get_contents(database_path('migrations/'.self::MIGRATION.'.php'))) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        $this->assertStringNotContainsString('App\\', $code);
    }
}
